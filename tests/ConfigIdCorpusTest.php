<?php

declare(strict_types=1);

namespace Pboot\Tests;

use Pboot\Config\ConfigClient;
use Pboot\Config\ConfigEvent;
use Pboot\Config\MappingConfigCenterSource;
use Pboot\Distributed\MemoryWorkerIdAllocator;
use Pboot\Distributed\Snowflake;
use PHPUnit\Framework\TestCase;

/**
 * 配置中心与分布式 ID 语料对照 ✓ —— 五语言共用同一份 ✓。
 *
 * <p>语料本体：{@code tests/fixtures/config_id_corpus.json} ✓（基准在 gboot-cloud 仓 ✓）
 * 语义基准：家族规范 {@code CONFIG-BEHAVIOR.md}（X01~X20 ✓）与
 * {@code ID-BEHAVIOR.md}（Y01~Y20 ✓）。</p>
 *
 * <p>同一操作序列在五语言里必须产生**同样的行为** ✓。</p>
 */
final class ConfigIdCorpusTest extends TestCase
{
    /** 语料路径 ✓。 */
    private const CORPUS = __DIR__ . '/fixtures/config_id_corpus.json';

    /**
     * 读语料 ✓。
     *
     * @return array<string, mixed> 语料 ✓
     */
    private function corpus(): array
    {
        $raw = file_get_contents(self::CORPUS);
        $this->assertNotFalse($raw, '语料文件缺失');
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($data, '语料解析失败');
        return $data;
    }

    /**
     * 把节点读成 string 表 ✓。
     *
     * @param mixed $node 节点 ✓
     *
     * @return array<string, string> 配置表 ✓
     */
    private function stringMap(mixed $node): array
    {
        if (!is_array($node)) {
            return [];
        }
        $result = [];
        foreach ($node as $key => $value) {
            $result[(string) $key] = is_scalar($value) ? (string) $value : '';
        }
        return $result;
    }

    /**
     * 把事件渲染成可比对的文本 ✓（五语言统一格式 ✓）。
     *
     * @param ConfigEvent $event 事件 ✓
     *
     * @return string 文本 ✓
     */
    private function eventText(ConfigEvent $event): string
    {
        return match ($event->type) {
            ConfigEvent::ADDED => $event->key . ':added:' . $event->value,
            ConfigEvent::UPDATED => $event->key . ':updated:' . $event->oldValue . '->' . $event->value,
            ConfigEvent::REMOVED => $event->key . ':removed:' . $event->oldValue,
            default => $event->key . ':unknown',
        };
    }

    /** 逐条核对配置语料 ✓。 */
    public function testCorpusConfig(): void
    {
        $corpus = $this->corpus();
        $this->assertNotEmpty($corpus['config_cases'], '配置语料为空');
        foreach ($corpus['config_cases'] as $item) {
            $id = (string) $item['id'];
            $defaults = $this->stringMap($item['defaults'] ?? null);
            $remote = $this->stringMap($item['remote'] ?? null);
            $overrides = $this->stringMap($item['overrides'] ?? null);
            $watchKeys = array_map('strval', $item['watch_keys'] ?? []);
            $expectedEvents = array_map('strval', $item['expect_events'] ?? []);

            $source = new MappingConfigCenterSource($remote);
            $client = new ConfigClient($source, $defaults);
            $events = [];
            $client->watch(function (ConfigEvent $event) use (&$events): void {
                $events[] = $this->eventText($event);
            }, $watchKeys === [] ? null : $watchKeys);
            // 初始覆盖要在**首次 refresh 之前**设 ✓（X01 ✓）
            foreach ($overrides as $key => $value) {
                $client->override((string) $key, (string) $value, false);
            }

            $steps = $item['steps'] ?? [];
            if ($steps === []) {
                $client->refresh();
            } else {
                foreach ($steps as $step) {
                    $op = (string) $step['op'];
                    $key = (string) ($step['key'] ?? '');
                    $value = (string) ($step['value'] ?? '');
                    switch ($op) {
                        case 'refresh':
                            $client->refresh();
                            break;
                        case 'set':
                            $source->set($key, $value);
                            break;
                        case 'remove':
                            $source->remove($key);
                            break;
                        case 'override':
                            $client->override($key, $value, true);
                            break;
                        case 'clear_override':
                            $client->clearOverride($key);
                            break;
                        case 'apply':
                            $snapshot = $client->all();
                            $snapshot[$key] = $value;
                            $client->apply($snapshot);
                            break;
                        default:
                            $this->fail($id . ' 未知操作：' . $op);
                    }
                }
            }

            if (isset($item['expect_value_count'])) {
                $this->assertCount((int) $item['expect_value_count'], $client->all(), $id . ' 配置项数不对');
            }
            foreach ($this->stringMap($item['expect_values'] ?? null) as $key => $expected) {
                $actual = $client->get((string) $key);
                $this->assertNotNull($actual, $id . ' 键 ' . $key . ' 不该缺失');
                $this->assertSame($expected, $actual, $id . ' 键 ' . $key);
            }
            foreach ($item['expect_absent'] ?? [] as $key) {
                $this->assertNull($client->get((string) $key), $id . ' 键 ' . $key . ' 应缺失');
            }
            foreach ($this->stringMap($item['expect_remote_unchanged'] ?? null) as $key => $expected) {
                $this->assertSame(
                    $expected,
                    $source->fetch()[(string) $key] ?? null,
                    $id . ' 远端键 ' . $key . ' 不该被改'
                );
            }
            if ($expectedEvents !== []) {
                $this->assertCount(count($expectedEvents), $events, $id . ' 事件数不对：' . json_encode($events));
                foreach ($expectedEvents as $index => $expected) {
                    $this->assertSame($expected, $events[$index], $id . ' 第 ' . $index . ' 个事件不对');
                }
            }
        }
    }

    /** 逐条核对 ID 语料 ✓。 */
    public function testCorpusId(): void
    {
        $corpus = $this->corpus();
        $this->assertNotEmpty($corpus['id_cases'], 'ID 语料为空');
        foreach ($corpus['id_cases'] as $item) {
            $id = (string) $item['id'];
            $expect = (string) ($item['expect'] ?? '');
            $workerId = (int) ($item['worker_id'] ?? 0);
            $count = (int) ($item['count'] ?? 0);

            if ($expect === '') {
                $this->assertSame(
                    (int) ($item['expect_worker_id'] ?? 0),
                    (new Snowflake($workerId))->workerId(),
                    $id . ' 机器号不对'
                );
                continue;
            }
            switch ($expect) {
                case 'monotonic_unique':
                    $snowflake = new Snowflake($workerId);
                    $previous = -1;
                    $seen = [];
                    for ($i = 0; $i < $count; $i++) {
                        $value = $snowflake->nextId();
                        $this->assertGreaterThan($previous, $value, $id . ' ID 应递增');
                        $this->assertArrayNotHasKey((string) $value, $seen, $id . ' ID 重复');
                        $seen[(string) $value] = true;
                        $previous = $value;
                    }
                    break;
                case 'sequence_increments':
                    $fixed = microtime(true);
                    $snowflake = new Snowflake($workerId, Snowflake::EPOCH, Snowflake::MAX_BACKWARDS_MS, static fn (): float => $fixed);
                    $previous = $snowflake->nextId();
                    for ($i = 0; $i < $count; $i++) {
                        $value = $snowflake->nextId();
                        $this->assertSame($previous + 1, $value, $id . ' 同毫秒应 +1');
                        $previous = $value;
                    }
                    break;
                case 'cross_worker_unique':
                    $seen = [];
                    foreach ($item['worker_ids'] as $worker) {
                        $snowflake = new Snowflake((int) $worker);
                        for ($i = 0; $i < $count; $i++) {
                            $value = $snowflake->nextId();
                            $this->assertArrayNotHasKey((string) $value, $seen, $id . ' 跨机器号撞号');
                            $seen[(string) $value] = true;
                        }
                    }
                    break;
                case 'worker_roundtrip':
                    $snowflake = new Snowflake($workerId);
                    for ($i = 0; $i < $count; $i++) {
                        $this->assertSame(
                            $workerId,
                            Snowflake::workerIdOf($snowflake->nextId()),
                            $id . ' 机器号解析不对称'
                        );
                    }
                    break;
                case 'sequence_roundtrip':
                    $fixed = microtime(true);
                    $snowflake = new Snowflake($workerId, Snowflake::EPOCH, Snowflake::MAX_BACKWARDS_MS, static fn (): float => $fixed);
                    for ($i = 0; $i < $count; $i++) {
                        $this->assertSame(
                            $i,
                            Snowflake::sequenceOf($snowflake->nextId()),
                            $id . ' 序列号解析不对称'
                        );
                    }
                    break;
                case 'string_roundtrip':
                    $snowflake = new Snowflake($workerId);
                    for ($i = 0; $i < $count; $i++) {
                        $text = $snowflake->nextIdAsString();
                        $this->assertGreaterThan(0, (int) $text, $id . ' 字符串应可解析');
                    }
                    break;
                case 'bit_layout':
                    $snowflake = new Snowflake($workerId);
                    for ($i = 0; $i < $count; $i++) {
                        $value = $snowflake->nextId();
                        $this->assertGreaterThan(0, $value, $id . ' 符号位恒为 0 → ID 必须为正');
                        $this->assertSame($workerId, Snowflake::workerIdOf($value), $id . ' 机器号解析不对称');
                        $this->assertLessThanOrEqual(Snowflake::MAX_SEQUENCE, Snowflake::sequenceOf($value), $id . ' 序列号应落在 12 位内');
                    }
                    break;
                case 'epoch_matches_family':
                    $this->assertSame(1704067200000, Snowflake::EPOCH, $id . ' epoch 应为 2024-01-01T00:00:00Z');
                    break;
                case 'capacity':
                    $this->assertSame(4095, Snowflake::MAX_SEQUENCE, $id . ' 序列上限不对');
                    $this->assertSame(1023, Snowflake::MAX_WORKER, $id . ' 机器号上限不对');
                    break;
                case 'small_clock_drift':
                    $base = microtime(true);
                    $now = $base;
                    $snowflake = new Snowflake($workerId, Snowflake::EPOCH, Snowflake::MAX_BACKWARDS_MS, static function () use (&$now): float {
                        return $now;
                    });
                    $snowflake->nextId();
                    $now = $base - 3.0;
                    $this->assertGreaterThan(0, $snowflake->nextId(), $id . ' 小幅回拨不该报错');
                    break;
                case 'no_duplicate_under_drift':
                    $base = microtime(true);
                    $now = $base;
                    $snowflake = new Snowflake($workerId, Snowflake::EPOCH, Snowflake::MAX_BACKWARDS_MS, static function () use (&$now): float {
                        return $now;
                    });
                    $first = $snowflake->nextId();
                    $now = $base - 6.0;
                    try {
                        $snowflake->nextId();
                        $this->fail($id . ' 大幅回拨应拒绝生成');
                    } catch (\RuntimeException) {
                        // 预期 ✓
                    }
                    $now = $base;
                    $this->assertNotSame($first, $snowflake->nextId(), $id . ' 不该生成重复 ID');
                    break;
                case 'timestamp_roundtrip':
                    $snowflake = new Snowflake($workerId);
                    for ($i = 0; $i < $count; $i++) {
                        $this->assertGreaterThan(0, Snowflake::timestampOf($snowflake->nextId()), $id . ' 时间戳应可解析');
                    }
                    break;
                case 'allocator_stable':
                    $allocator = new MemoryWorkerIdAllocator();
                    $first = $allocator->allocate('instance-a');
                    $this->assertSame($first, $allocator->allocate('instance-a'), $id . ' 同实例应拿同一个机器号');
                    break;
                case 'allocator_distinct':
                    $allocator = new MemoryWorkerIdAllocator();
                    $this->assertNotSame(
                        $allocator->allocate('a'),
                        $allocator->allocate('b'),
                        $id . ' 不同实例应拿不同机器号'
                    );
                    break;
                case 'allocator_release_reusable':
                    $allocator = new MemoryWorkerIdAllocator();
                    $worker = $allocator->allocate('a');
                    $allocator->release('a');
                    $this->assertSame($worker, $allocator->allocate('b'), $id . ' 释放的机器号应能复用');
                    break;
                case 'allocator_exhausted':
                    $allocator = new MemoryWorkerIdAllocator();
                    for ($i = 0; $i <= Snowflake::MAX_WORKER; $i++) {
                        $allocator->allocate('instance-' . $i);
                    }
                    $this->expectException(\RuntimeException::class);
                    $allocator->allocate('overflow');
                    break;
                default:
                    $this->fail($id . ' 未知断言类型：' . $expect);
            }
        }
    }

    /** 逐条核对错误路径语料 ✓。 */
    public function testCorpusError(): void
    {
        $corpus = $this->corpus();
        $this->assertNotEmpty($corpus['error_cases'], '错误语料为空');
        foreach ($corpus['error_cases'] as $item) {
            $id = (string) $item['id'];
            $kind = (string) $item['kind'];
            $expectError = (bool) ($item['expect_error'] ?? false);
            switch ($kind) {
                case 'config':
                    $defaults = $this->stringMap($item['defaults'] ?? null);
                    $remote = $this->stringMap($item['remote'] ?? null);
                    $source = new MappingConfigCenterSource($remote);
                    $client = new ConfigClient($source, $defaults);
                    $client->refresh();
                    $broken = new ConfigClient(new BrokenCorpusSource(), $defaults);
                    if ($expectError) {
                        try {
                            $broken->refresh();
                            $this->fail($id . ' 拉取失败应报错');
                        } catch (\RuntimeException) {
                            // 预期 ✓
                        }
                    }
                    if (isset($item['expect_value_count'])) {
                $this->assertCount((int) $item['expect_value_count'], $client->all(), $id . ' 配置项数不对');
            }
            foreach ($this->stringMap($item['expect_values'] ?? null) as $key => $expected) {
                        $this->assertSame($expected, $client->get((string) $key), $id . ' 键 ' . $key);
                    }
                    break;
                case 'id':
                    $base = microtime(true);
                    $now = $base;
                    $snowflake = new Snowflake(1, Snowflake::EPOCH, Snowflake::MAX_BACKWARDS_MS, static function () use (&$now): float {
                        return $now;
                    });
                    $snowflake->nextId();
                    $now = $base - 6.0;
                    if ($expectError) {
                        $this->expectException(\RuntimeException::class);
                        $snowflake->nextId();
                    }
                    break;
                default:
                    $this->fail($id . ' 未知类型：' . $kind);
            }
        }
    }
}

/**
 * 总是失败的配置源 ✓。
 */
final class BrokenCorpusSource implements \Pboot\Config\ConfigCenterSource
{
    public function fetch(): array
    {
        throw new \RuntimeException('配置源不可用');
    }

    public function name(): string
    {
        return 'broken';
    }
}
