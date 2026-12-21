<?php

declare(strict_types=1);

namespace Pboot\Tests;

use Pboot\Distributed\MemoryLock;
use Pboot\Distributed\MemoryTxLog;
use Pboot\Distributed\Saga;
use Pboot\Distributed\Tcc;
use PHPUnit\Framework\TestCase;

/**
 * 分布式事务与锁语料对照 ✓（家族规范 D01~D20 ✓）。
 *
 * <p>与 Go / Java / Python / Rust 共用同一份 {@code distributed_corpus.json} ✓ ——
 * 同一操作序列在五语言里必须产生**同样的行为** ✓。</p>
 */
class DistributedCorpusTest extends TestCase
{
    /** @return array<string, mixed> */
    private function corpus(): array
    {
        $raw = file_get_contents(__DIR__ . '/fixtures/distributed_corpus.json');
        self::assertNotFalse($raw, '语料文件缺失');
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        return $data;
    }

    /** 逐条核对锁行为 ✓（D01~D06 ✓）。 */
    public function testCorpusLock(): void
    {
        foreach ($this->corpus()['lock_cases'] as $item) {
            $this->assertIsArray($item);
            $lock = new MemoryLock(0.5);
            $handle = null;
            $acquired = [];
            $locked = [];
            foreach ($item['operations'] as $operation) {
                $parts = explode(':', (string) $operation, 2);
                switch ($parts[0]) {
                    case 'try':
                        $key = $parts[1] ?? 'k';
                        $handle = $lock->tryLock($key);
                        $acquired[] = $handle !== null;
                        break;
                    case 'release':
                        $handle?->unlock();
                        $handle = null;
                        break;
                    case 'expire':
                        // D03：手动推进租约到已过期 ✓（模拟持有者崩溃 ✓ 不用真等 ✓）
                        $lock->expireLease($parts[1] ?? 'k');
                        break;
                    case 'locked':
                        $locked[] = $lock->locked($parts[1] ?? 'k');
                        break;
                }
            }
            foreach ($item['expect_acquired'] ?? [] as $index => $want) {
                self::assertSame($want, $acquired[$index] ?? null, $item['id'] . ' 第 ' . ($index + 1) . ' 次');
            }
            foreach ($item['expect_locked'] ?? [] as $index => $want) {
                self::assertSame($want, $locked[$index] ?? null, $item['id'] . ' 第 ' . ($index + 1) . ' 次查询');
            }
        }
    }

    /** 逐条核对 TCC 行为 ✓（D07~D12 ✓）。 */
    public function testCorpusTcc(): void
    {
        foreach ($this->corpus()['tcc_cases'] as $item) {
            $log = new MemoryTxLog();
            $tcc = (new Tcc('corpus'))->log($log);
            if (!empty($item['replay'])) {
                $tcc->idempotent(true);
            }
            foreach ($item['participants'] as $participant) {
                $name = (string) $participant['name'];
                $try = $participant['try'];
                $confirm = $participant['confirm'];
                $cancel = $participant['cancel'];
                $tcc = $tcc->participant(
                    $name,
                    self::outcome($try),
                    self::outcome($confirm),
                    self::outcome($cancel),
                );
            }
            $state = $tcc->execute('tx-1');
            self::assertSame($item['expect_state'], $state, $item['id']);
            $this->assertPhases($log->entries('tx-1'), $item['expect_phases'], $item['id']);

            if (!empty($item['replay'])) {
                // D11：同 txID 重复执行 → 已提交 ✓ 不重复跑 ✓
                $again = $tcc->execute('tx-1');
                self::assertSame($item['expect_replay_state'], $again, $item['id'] . ' 重放');
            }
        }
    }

    /** 逐条核对 Saga 行为 ✓（D13~D17 ✓）。 */
    public function testCorpusSaga(): void
    {
        foreach ($this->corpus()['saga_cases'] as $item) {
            $log = new MemoryTxLog();
            $saga = (new Saga('corpus'))->log($log);
            if (!empty($item['idempotent_compensation'])) {
                $saga->idempotentCompensation(true);
            }
            foreach ($item['steps'] as $step) {
                $action = $step['action'];
                $compensation = $step['compensation'];
                $saga = $saga->step(
                    (string) $step['name'],
                    self::outcome($action),
                    self::outcome($compensation),
                );
            }
            $state = $saga->run();
            self::assertSame($item['expect_state'], $state, $item['id']);
            $this->assertPhases($log->entries('corpus'), $item['expect_phases'], $item['id']);
        }
    }

    /** 逐条核对失败信息 ✓（D20 ✓）。 */
    public function testCorpusError(): void
    {
        foreach ($this->corpus()['error_cases'] as $item) {
            $message = '';
            if ($item['kind'] === 'tcc') {
                $tcc = new Tcc('corpus');
                foreach ($item['participants'] as $participant) {
                    $name = (string) $participant['name'];
                    $try = $participant['try'];
                    $confirm = $participant['confirm'];
                    $cancel = $participant['cancel'];
                    $tcc = $tcc->participant(
                        $name,
                        self::outcome($try),
                        self::outcome($confirm),
                        self::outcome($cancel),
                    );
                }
                $tcc->execute('tx-err');
                $message = $tcc->lastError()?->getMessage() ?? '';
            } else {
                $saga = new Saga('corpus');
                foreach ($item['steps'] as $step) {
                    $action = $step['action'];
                    $compensation = $step['compensation'];
                    $saga = $saga->step(
                        (string) $step['name'],
                        self::outcome($action),
                        self::outcome($compensation),
                    );
                }
                $saga->run();
                $message = $saga->lastError()?->getMessage() ?? '';
            }
            self::assertNotSame('', $message, $item['id']);
            foreach ($item['expect_error_contains'] ?? [] as $want) {
                self::assertStringContainsString((string) $want, $message, $item['id']);
            }
        }
    }

    /**
     * 把语料的 ok/fail 转成回调 ✓。
     *
     * @return callable|null ok → 成功回调 ✓ fail → 抛错回调 ✓
     */
    private static function outcome(?string $value): ?callable
    {
        if ($value === null) {
            return null;
        }
        if ($value === 'fail') {
            return static fn (): never => throw new \RuntimeException('failed');
        }
        return static fn (): bool => true;
    }

    /**
     * 核对**阶段序列** ✓（顺序敏感 ✓ —— 阶段顺序是规范的一部分 ✓）。
     *
     * <p>各语言的日志**格式**不同 ✓ —— 但**阶段语义**必须一样 ✓。</p>
     *
     * @param array<int, string> $got
     * @param array<int, string> $want
     */
    private function assertPhases(array $got, array $want, string $id): void
    {
        self::assertSame($want, self::mapPhases($got), $id . ' 阶段序列');
    }

    /**
     * 把日志映射成阶段序列 ✓。
     *
     * @param array<int, string> $log
     *
     * @return array<int, string>
     */
    private static function mapPhases(array $log): array
    {
        $out = [];
        foreach ($log as $line) {
            if (str_starts_with($line, 'try-failed:')) {
                $out[] = 'try-failed';
            } elseif (str_starts_with($line, 'confirm-failed:')) {
                $out[] = 'confirm-failed';
            } elseif (str_starts_with($line, 'try:')) {
                $out[] = 'try';
            } elseif (str_starts_with($line, 'confirm:')) {
                $out[] = 'confirm';
            } elseif (str_starts_with($line, 'cancel:')) {
                $out[] = 'cancel';
            } elseif (str_starts_with($line, 'compensate-failed:')) {
                $out[] = 'compensate-failed';
            } elseif (str_starts_with($line, 'compensated:')) {
                $out[] = 'compensated';
            } elseif (str_starts_with($line, 'done:')) {
                $out[] = 'done';
            } elseif (str_starts_with($line, 'failed:')) {
                $out[] = 'failed';
            } elseif ($line === 'committed') {
                $out[] = 'committed';
            } elseif ($line === 'rolled-back') {
                $out[] = 'rolled-back';
            } elseif ($line === 'compensated') {
                $out[] = 'compensated';
            } elseif ($line === 'partial') {
                $out[] = 'partial';
            } elseif ($line === 'done') {
                $out[] = 'done';
            }
        }
        return $out;
    }
}
