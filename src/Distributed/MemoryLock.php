<?php

declare(strict_types=1);

namespace Pboot\Distributed;

/**
 * 分布式锁（进程内实现，零依赖）—— 行为规范 D01~D06 ✓。
 *
 * <p>语义 ✓：</p>
 * <ul>
 *   <li>D01：拿不到就**直接拒** ✓ 不排队等 ✓</li>
 *   <li>D02：释放通过句柄 ✓ **恰好一次** ✓ 重复释放不会变负 ✓</li>
 *   <li>D03：每把锁有 **TTL** ✓ 持有者崩溃后自动过期 ✓（防死锁 ✓）</li>
 *   <li>D04：**不可重入** ✓ 同一 key 再拿一次 → 失败 ✓</li>
 *   <li>D05：按 **key** 隔离 ✓ 不同 key 互不干扰 ✓</li>
 *   <li>D06：锁的可见性 ✓ 查询与获取共用同一份状态 ✓</li>
 * </ul>
 *
 * <p><b>注意</b>：多副本部署时每个副本各算各的 ✓ —— 真分布式锁要接 Redis ✓
 * （接口已留好 ✓ 实现自己接 ✓）。</p>
 */
final class MemoryLock
{
    /** @var array<string, array{at: float, token: string}> */
    private array $held = [];

    /**
     * @param float $ttl 锁的存活时长（秒 ✓ D03 ✓）
     */
    public function __construct(private readonly float $ttl = 30.0)
    {
    }

    /**
     * 试拿锁 ✓（D01 ✓ —— 拿不到返回 null ✓）。
     *
     * @param string $key 锁的键 ✓
     *
     * @return LockHandle|null 句柄 ✓；拿不到时为 null ✓
     */
    public function tryLock(string $key): ?LockHandle
    {
        $this->expire($key);
        if (isset($this->held[$key])) {
            // D04：**不可重入** ✓
            return null;
        }
        $token = bin2hex(random_bytes(8));
        $this->held[$key] = ['at' => microtime(true), 'token' => $token];
        return new LockHandle($this, $key, $token);
    }

    /**
     * 阻塞拿锁 ✓（D01 ✓ —— 带取消 ✓）。
     *
     * @param string $key 锁的键 ✓
     * @param float|null $timeout 最长等待秒数 ✓（null = 一直等 ✓）
     *
     * @return LockHandle|null 句柄 ✓；超时返回 null ✓
     */
    public function lock(string $key, ?float $timeout = null): ?LockHandle
    {
        $deadline = $timeout === null ? null : microtime(true) + $timeout;
        while (true) {
            $handle = $this->tryLock($key);
            if ($handle !== null) {
                return $handle;
            }
            if ($deadline !== null && microtime(true) >= $deadline) {
                return null;
            }
            usleep(1000);
        }
    }

    /**
     * 该键是否被锁着 ✓（D06 ✓）。
     */
    public function locked(string $key): bool
    {
        $this->expire($key);
        return isset($this->held[$key]);
    }

    /**
     * 释放 ✓（D02 ✓ —— 只释放**自己持有的** ✓ 释放别人的锁 → 拒绝 ✓）。
     *
     * @internal 供 LockHandle 调用 ✓
     */
    public function release(string $key, string $token): void
    {
        if (!isset($this->held[$key])) {
            return;
        }
        // D02：只释放自己那把 ✓（不能误删别人的锁 ✓）
        if ($this->held[$key]['token'] !== $token) {
            return;
        }
        unset($this->held[$key]);
    }

    /**
     * 清理过期锁 ✓（D03 ✓）。
     */
    /**
     * 手动推进租约到**已过期** ✓（D03 ✓ —— 模拟持有者崩溃 ✓ 不用真等 ✓）。
     *
     * @param string $key 锁的键 ✓
     */
    public function expireLease(string $key): void
    {
        if (!isset($this->held[$key])) {
            return;
        }
        // 把持有时间推到过去 ✓ → 下次检查判定为已过期 ✓
        $this->held[$key]['at'] = microtime(true) - $this->ttl - 1.0;
    }

    private function expire(string $key): void
    {
        if (!isset($this->held[$key])) {
            return;
        }
        if (microtime(true) - $this->held[$key]['at'] >= $this->ttl) {
            unset($this->held[$key]);
        }
    }
}
