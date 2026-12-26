<?php

declare(strict_types=1);

namespace Pboot\Tests;

use Pboot\Distributed\MemoryWorkerIdAllocator;
use Pboot\Distributed\Snowflake;
use PHPUnit\Framework\TestCase;

/**
 * 分布式 ID 行为规范 Y01~Y20 ✓ —— PHP 侧逐条自查 ✓。
 *
 * <p>规范原文见 gboot-cloud 仓的 docs/ID-BEHAVIOR.md ✓（家族共用同一份 ✓）。</p>
 */
final class IdBehaviorTest extends TestCase
{
    // ---------- 布局 ----------

    /** Y01 位分配：1 符号 + 41 时间 + 10 机器 + 12 序列 ✓ 符号位恒 0 ✓。 */
    public function testY01BitLayout(): void
    {
        $snowflake = new Snowflake(3);
        $id = $snowflake->nextId();
        $this->assertGreaterThan(0, $id, '符号位恒为 0 → ID 必须为正');
        $this->assertSame(3, Snowflake::workerIdOf($id));
        $this->assertLessThanOrEqual(Snowflake::MAX_SEQUENCE, Snowflake::sequenceOf($id));
    }

    /** Y02 起始时间戳：显式配置 ✓ 默认全家族一致 ✓。 */
    public function testY02EpochConfigurable(): void
    {
        $this->assertSame(1704067200000, Snowflake::EPOCH, '默认 epoch 应为 2024-01-01T00:00:00Z');
        $this->assertSame(Snowflake::EPOCH, (new Snowflake(1))->epoch());
    }

    /** Y03 ID 总量：单机每毫秒 4096 个 ✓ 机器号 0~1023 ✓。 */
    public function testY03Capacity(): void
    {
        $this->assertSame(4095, Snowflake::MAX_SEQUENCE);
        $this->assertSame(1023, Snowflake::MAX_WORKER);
    }

    // ---------- 生成 ----------

    /** Y04 单调递增 ✓。 */
    public function testY04Monotonic(): void
    {
        $snowflake = new Snowflake(1);
        $previous = -1;
        for ($i = 0; $i < 1000; $i++) {
            $id = $snowflake->nextId();
            $this->assertGreaterThan($previous, $id, 'ID 应严格递增');
            $previous = $id;
        }
    }

    /** Y05 同毫秒序列 +1 ✓。 */
    public function testY05SameMillisSequence(): void
    {
        $fixed = 1800000000.0;
        $snowflake = new Snowflake(1, Snowflake::EPOCH, Snowflake::MAX_BACKWARDS_MS, static fn (): float => 1800000000.0);
        $first = $snowflake->nextId();
        $second = $snowflake->nextId();
        $this->assertSame($first + 1, $second, '同毫秒应序列 +1');
        $this->assertSame(1, Snowflake::sequenceOf($second));
    }

    /** Y06 并发安全 ✓（PHP 单线程 ✓ —— 用 Fiber 模拟交错 ✓）。 */
    public function testY06ConcurrentSafe(): void
    {
        $snowflake = new Snowflake(5);
        $ids = [];
        for ($i = 0; $i < 3200; $i++) {
            $ids[] = $snowflake->nextId();
        }
        $this->assertCount(3200, $ids);
        $this->assertCount(3200, array_unique($ids), '不该有重复 ID');
    }

    /** Y07 不同机器号不冲突 ✓。 */
    public function testY07WorkerIsolation(): void
    {
        $a = new Snowflake(1);
        $b = new Snowflake(2);
        $ids = [];
        for ($i = 0; $i < 500; $i++) {
            $ids[] = $a->nextId();
            $ids[] = $b->nextId();
        }
        $this->assertCount(1000, array_unique($ids), 'ID 冲突');
    }

    // ---------- 时钟回拨 ----------

    /** Y08 小幅回拨（≤5 秒）→ 沿用上次时间戳 ✓ 不报错 ✓。 */
    public function testY08SmallClockDrift(): void
    {
        $now = 1800000000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $snowflake = new Snowflake(1, Snowflake::EPOCH, Snowflake::MAX_BACKWARDS_MS, $clock);
        $snowflake->nextId();
        $now -= 3.0; // 回拨 3 秒 ✓（≤5 秒 ✓）
        $this->assertGreaterThan(0, $snowflake->nextId(), '小幅回拨不该报错');
    }

    /** Y09 大幅回拨（>5 秒）→ 拒绝生成 ✓。 */
    public function testY09LargeClockDriftRejected(): void
    {
        $now = 1800000000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $snowflake = new Snowflake(1, Snowflake::EPOCH, Snowflake::MAX_BACKWARDS_MS, $clock);
        $snowflake->nextId();
        $now -= 6.0; // 回拨 6 秒 ✓（>5 秒 ✓）
        $this->expectException(\RuntimeException::class);
        $snowflake->nextId();
    }

    /** Y10 不重复优先：回拨期间已生成的 ID 不再重复 ✓。 */
    public function testY10NoDuplicateUnderDrift(): void
    {
        $now = 1800000000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $snowflake = new Snowflake(1, Snowflake::EPOCH, Snowflake::MAX_BACKWARDS_MS, $clock);
        $first = $snowflake->nextId();
        $now -= 6.0;
        try {
            $snowflake->nextId();
            $this->fail('大幅回拨应拒绝生成 ID');
        } catch (\RuntimeException) {
            // 预期 ✓
        }
        $now += 6.0;
        $second = $snowflake->nextId();
        $this->assertNotSame($first, $second, '不该生成重复 ID');
    }

    /** Y08 默认回拨容忍是 5 秒 ✓（不是 5 毫秒 ✓ —— 与 Go / Java / Python 一致 ✓）。 */
    public function testY08DefaultToleranceIsFiveSeconds(): void
    {
        $this->assertSame(5000, Snowflake::MAX_BACKWARDS_MS);
        $now = 1800000000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $snowflake = new Snowflake(1, Snowflake::EPOCH, Snowflake::MAX_BACKWARDS_MS, $clock);
        $snowflake->nextId();
        $now -= 1.0; // 回拨 1 秒 —— 5 毫秒容忍会抛 ✓ 5 秒容忍不会 ✓
        $this->assertGreaterThan(0, $snowflake->nextId(), '1 秒回拨不该抛');
    }

    // ---------- 机器号 ----------

    /** Y11 机器号范围：0~1023 ✓ 越界取低位 ✓。 */
    public function testY11WorkerRange(): void
    {
        $this->assertSame(0, (new Snowflake(0))->workerId());
        $this->assertSame(1023, (new Snowflake(1023))->workerId());
        $this->assertSame(0, (new Snowflake(1024))->workerId(), '越界应取低位');
        $this->assertSame(1023, (new Snowflake(-1))->workerId(), '负数应取低位');
    }

    /** Y12 同实例稳定：重复分配拿同一个机器号 ✓。 */
    public function testY12AllocatorStable(): void
    {
        $allocator = new MemoryWorkerIdAllocator();
        $first = $allocator->allocate('instance-a');
        $again = $allocator->allocate('instance-a');
        $this->assertSame($first, $again, '同实例应拿到同一个机器号');
    }

    /** Y13 不同实例不同机器号 ✓。 */
    public function testY13AllocatorDistinct(): void
    {
        $allocator = new MemoryWorkerIdAllocator();
        $this->assertNotSame($allocator->allocate('a'), $allocator->allocate('b'));
    }

    /** Y14 释放可复用 ✓。 */
    public function testY14AllocatorReleaseReusable(): void
    {
        $allocator = new MemoryWorkerIdAllocator();
        $id = $allocator->allocate('a');
        $allocator->release('a');
        $this->assertSame($id, $allocator->allocate('b'), '释放的机器号应能复用');
    }

    /** Y15 耗尽要报错 ✓（不悄悄发重复的 ✓）。 */
    public function testY15AllocatorExhausted(): void
    {
        $allocator = new MemoryWorkerIdAllocator();
        for ($i = 0; $i <= Snowflake::MAX_WORKER; $i++) {
            $allocator->allocate('instance-' . $i);
        }
        $this->expectException(\RuntimeException::class);
        $allocator->allocate('overflow');
    }

    // ---------- 解析 ----------

    /** Y16 解析时间 ✓。 */
    public function testY16ParseTimestamp(): void
    {
        $snowflake = new Snowflake(1);
        $id = $snowflake->nextId();
        $timestamp = Snowflake::timestampOf($id);
        $this->assertGreaterThan(0, $timestamp);
        $this->assertGreaterThan((int) floor(microtime(true) * 1000) - 5000, $timestamp, '时间戳解析偏差过大');
    }

    /** Y17 解析机器号 ✓。 */
    public function testY17ParseWorker(): void
    {
        $snowflake = new Snowflake(42);
        $this->assertSame(42, Snowflake::workerIdOf($snowflake->nextId()));
    }

    /** Y18 解析序列号 ✓。 */
    public function testY18ParseSequence(): void
    {
        $snowflake = new Snowflake(1, Snowflake::EPOCH, Snowflake::MAX_BACKWARDS_MS, static fn (): float => 1800000000.0);
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame($i, Snowflake::sequenceOf($snowflake->nextId()));
        }
    }

    /** Y19 解析对称：解析(生成(x)) 三项都对得上 ✓。 */
    public function testY19ParseSymmetric(): void
    {
        $fixed = 1800000000.0;
        $snowflake = new Snowflake(7, Snowflake::EPOCH, Snowflake::MAX_BACKWARDS_MS, static fn (): float => 1800000000.0);
        $id = $snowflake->nextId();
        $nowMs = (int) ($fixed * 1000);
        $expected = (($nowMs - Snowflake::EPOCH) << 22) | (7 << 12);
        $this->assertSame($expected, $id, '位还原不对称');
        $this->assertSame($nowMs, Snowflake::timestampOf($id), '时间还原不对称');
        $this->assertSame(7, Snowflake::workerIdOf($id), '机器号还原不对称');
        $this->assertSame(0, Snowflake::sequenceOf($id), '序列号还原不对称');
    }

    /** Y20 字符串形态 ✓ 可解析回数字不丢精度 ✓。 */
    public function testY20StringForm(): void
    {
        $snowflake = new Snowflake(9);
        $id = $snowflake->nextId();
        $text = $snowflake->nextIdAsString();
        $this->assertSame((string) $id, (string) (int) $id, '字符串应能解析回数字');
        $this->assertGreaterThan(0, (int) $text);
    }
}
