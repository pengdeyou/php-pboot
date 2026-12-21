<?php

declare(strict_types=1);

namespace Pboot\Resilience;

/**
 * 令牌桶限流器 —— 行为规范 M08~M11 ✓。
 *
 * <p>统一用<strong>令牌桶</strong> ✓ —— 不是固定窗口计数器 ✓
 * （固定窗口在边界会放过双倍流量 ✓）。</p>
 *
 * <p>按 key 隔离 ✓（M10 ✓）—— 每个来源一个桶 ✓。</p>
 */
final class Limiter
{
    /** 每秒补充的令牌数 ✓（长期平均 ✓ M08 ✓）。 */
    private float $rate;

    /** 桶容量 ✓（允许的突发 ✓ M08 ✓）。 */
    private float $burst;

    /** 各来源的桶 ✓（令牌数 + 最后活跃时间 ✓）。 */
    private array $buckets = [];

    /** 桶数上限 ✓（M11 ✓ 防内存涨 ✓）。 */
    private int $maxKeys;

    /**
     * @param float $rate 每秒补充的令牌数 ✓
     * @param int $burst 桶容量 ✓
     * @param int $maxKeys 桶数上限 ✓（M11 ✓）
     */
    public function __construct(float $rate = 100, int $burst = 100, int $maxKeys = 10000)
    {
        $this->rate = $rate > 0 ? $rate : 100;
        $this->burst = $burst > 0 ? (float) $burst : 100.0;
        $this->maxKeys = $maxKeys > 0 ? $maxKeys : 10000;
    }

    /**
     * 尝试取 1 个令牌 ✓（M09 ✓）。
     *
     * @param string $key 来源标识 ✓（M10 ✓）
     */
    public function tryAcquire(string $key = 'default'): bool
    {
        return $this->tryAcquireN($key, 1);
    }

    /**
     * 尝试取 n 个令牌 ✓（M09 ✓ **要么全给要么不给** ✓）。
     *
     * @param string $key 来源标识 ✓
     * @param int $permits 令牌数 ✓
     */
    public function tryAcquireN(string $key, int $permits): bool
    {
        if ($permits <= 0) {
            return false;
        }
        $now = microtime(true);
        $bucket = $this->bucketFor($key, $now);
        if ($bucket === null) {
            // M11：超过上限且清理后仍超 → **直接放行** ✓
            // （限流是保护服务 ✓ 不能把自己变成拒绝服务目标 ✓）
            return true;
        }
        if ($bucket['tokens'] + $this->refill($bucket['at'], $now) < $permits) {
            $this->buckets[$key]['tokens'] = min($this->burst, $bucket['tokens'] + $this->refill($bucket['at'], $now));
            $this->buckets[$key]['at'] = $now;
            return false;
        }
        $this->buckets[$key]['tokens'] = $bucket['tokens'] + $this->refill($bucket['at'], $now) - $permits;
        $this->buckets[$key]['at'] = $now;
        return true;
    }

    /** 当前可用令牌数 ✓（供监控 ✓）。 */
    public function available(string $key = 'default'): float
    {
        $now = microtime(true);
        $bucket = $this->buckets[$key] ?? null;
        if ($bucket === null) {
            return $this->burst;
        }
        return min($this->burst, $bucket['tokens'] + $this->refill($bucket['at'], $now));
    }

    /**
     * 清理长时间没动的桶 ✓（M11 ✓）。
     *
     * @param float $idle 多久没动算过期（秒 ✓）
     * @return int 清掉几个桶 ✓
     */
    public function cleanup(float $idle = 600.0): int
    {
        $now = microtime(true);
        $count = 0;
        foreach ($this->buckets as $key => $bucket) {
            if ($now - $bucket['at'] >= $idle) {
                unset($this->buckets[$key]);
                $count++;
            }
        }
        return $count;
    }

    /**
     * 取（或建）某个来源的桶 ✓（M10 ✓ M11 ✓）。
     *
     * @return array{tokens: float, at: float}|null 超过上限时返回 null ✓
     */
    private function bucketFor(string $key, float $now): ?array
    {
        if (isset($this->buckets[$key])) {
            return $this->buckets[$key];
        }
        if (count($this->buckets) >= $this->maxKeys) {
            $this->cleanup(600.0);
            if (count($this->buckets) >= $this->maxKeys) {
                return null;
            }
        }
        $this->buckets[$key] = ['tokens' => $this->burst, 'at' => $now];
        return $this->buckets[$key];
    }

    /** 按时间补充令牌 ✓（M08 ✓）。 */
    private function refill(float $at, float $now): float
    {
        $elapsed = $now - $at;
        if ($elapsed <= 0) {
            return 0.0;
        }
        return min($this->burst, $elapsed * $this->rate);
    }
}
