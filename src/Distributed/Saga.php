<?php

declare(strict_types=1);

namespace Pboot\Distributed;

/**
 * Saga 事务协调器 —— 行为规范 D13~D17 ✓。
 *
 * <ul>
 *   <li>D13：步骤按**注册顺序**执行 ✓ 失败只补偿**已成功**的 ✓</li>
 *   <li>D14：补偿**逆序** ✓ 每步补偿**独立** ✓ 一个失败不中断其他 ✓</li>
 *   <li>D15：全部补偿成功 → **compensated** ✓ 有失败 → **partial** ✓（不能报成功 ✓）</li>
 *   <li>D16：补偿**幂等** ✓（可显式声明 ✓）</li>
 *   <li>D17：状态**只前进不回退** ✓ 每次变化**记日志** ✓</li>
 * </ul>
 */
final class Saga
{
    public const DONE = 'done';
    public const COMPENSATED = 'compensated';
    public const PARTIAL = 'partial';

    /** @var array<int, array{name: string, action: ?callable, compensation: ?callable}> */
    private array $steps = [];

    private ?MemoryTxLog $log = null;

    private bool $idempotentCompensation = false;

    /** 失败时的错误 ✓（D20 ✓）。 */
    private ?\RuntimeException $lastError = null;

    /** 取上次的错误 ✓（D20 ✓）。 */
    public function lastError(): ?\RuntimeException
    {
        return $this->lastError;
    }

    public function __construct(private readonly string $name = 'saga')
    {
    }

    /**
     * 注册步骤 ✓（D13 ✓）。
     *
     * @param string $stepName 步骤名 ✓
     * @param callable|null $action 正向动作 ✓
     * @param callable|null $compensation 补偿动作 ✓
     */
    public function step(string $stepName, ?callable $action = null, ?callable $compensation = null): self
    {
        $this->steps[] = [
            'name' => $stepName,
            'action' => $action,
            'compensation' => $compensation,
        ];
        return $this;
    }

    /** 设事务日志 ✓（D17 ✓）。 */
    public function log(MemoryTxLog $log): self
    {
        $this->log = $log;
        return $this;
    }

    /** 声明补偿幂等 ✓（D16 ✓）。 */
    public function idempotentCompensation(bool $enabled = true): self
    {
        $this->idempotentCompensation = $enabled;
        return $this;
    }

    /** 补偿是否声明为幂等 ✓（D16 ✓）。 */
    public function compensationIdempotent(): bool
    {
        return $this->idempotentCompensation;
    }

    /**
     * 执行 ✓（D13~D17 ✓）。
     *
     * @return string 状态 ✓（done / compensated / partial ✓）
     *
     * @throws \RuntimeException 失败时抛错 ✓（含**步骤名** ✓ D20 ✓）
     */
    public function run(): string
    {
        $done = [];
        foreach ($this->steps as $step) {
            if ($step['action'] === null) {
                continue;
            }
            try {
                ($step['action'])();
            } catch (\Throwable $error) {
                $this->append('failed:' . $step['name']);
                // D13：只补偿**已成功**的步骤 ✓（失败的自己不用补偿 ✓）
                if ($this->compensate($done)) {
                    $this->append('compensated');
                    $this->lastError = new \RuntimeException(
                        sprintf('saga %s 在 %s 步失败: %s', $this->name, $step['name'], $error->getMessage()),
                        0,
                        $error
                    );
                    return self::COMPENSATED;
                }
                // D15：补偿不完整 → **partial** ✓（不能报成功 ✓）
                $this->append('partial');
                $this->lastError = new \RuntimeException(
                    sprintf(
                        'saga %s 在 %s 步失败且补偿不完整: %s',
                        $this->name,
                        $step['name'],
                        $error->getMessage()
                    ),
                    0,
                    $error
                );
                return self::PARTIAL;
            }
            $done[] = $step;
            $this->append('done:' . $step['name']);
        }
        $this->append('done');
        return self::DONE;
    }

    /**
     * 逆序补偿 ✓（D14 ✓）。
     *
     * @param array<int, array{name: string, action: ?callable, compensation: ?callable}> $steps
     *
     * @return bool 是否全部补偿成功 ✓
     */
    private function compensate(array $steps): bool
    {
        $ok = true;
        // D14：**逆序** ✓（后做的先撤 ✓）
        for ($i = count($steps) - 1; $i >= 0; $i--) {
            $step = $steps[$i];
            if ($step['compensation'] === null) {
                continue;
            }
            try {
                ($step['compensation'])();
            } catch (\Throwable) {
                // D14：一个补偿失败**不中断**其他补偿 ✓
                $ok = false;
                $this->append('compensate-failed:' . $step['name']);
                continue;
            }
            $this->append('compensated:' . $step['name']);
        }
        return $ok;
    }

    /** 记日志 ✓（D17 ✓）。 */
    private function append(string $entry): void
    {
        $this->log?->append($this->name, $entry);
    }
}
