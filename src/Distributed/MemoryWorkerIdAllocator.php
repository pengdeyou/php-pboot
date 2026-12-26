<?php

declare(strict_types=1);

namespace Pboot\Distributed;

use RuntimeException;

/**
 * 进程内机器 ID 分配器 —— 行为规范 Y11~Y15 ✓。
 *
 * <p>单机 / 单进程场景够用 ✓ —— 跨机器部署要换成<b>共享存储</b>的实现 ✓
 * （比如拿注册中心当协调 ✓ 或用 Redis ✓）。</p>
 */
final class MemoryWorkerIdAllocator implements WorkerIdAllocator
{
    /** @var array<string, int> 实例 → 机器号 ✓ */
    private array $assigned = [];

    /** @var array<int, bool> 已占用的机器号 ✓ */
    private array $taken = [];

    public function allocate(string $instance): int
    {
        if (isset($this->assigned[$instance])) {
            // 同实例重复分配 → 返回同一个 ✓
            // （机器号变了 → 同一条记录的 ID 前缀就变了 ✓ 排序会乱 ✓）
            return $this->assigned[$instance];
        }
        // 从低位往上扫 ✓ —— **释放过的机器号能复用** ✓
        // （否则实例反复上下线会把机器号耗光 ✓）
        for ($id = 0; $id <= Snowflake::MAX_WORKER; $id++) {
            if (isset($this->taken[$id])) {
                continue;
            }
            $this->taken[$id] = true;
            $this->assigned[$instance] = $id;
            return $id;
        }
        throw new RuntimeException(sprintf('机器 ID 已耗尽（上限 %d）', Snowflake::MAX_WORKER));
    }

    public function release(string $instance): void
    {
        if (!isset($this->assigned[$instance])) {
            return;
        }
        $id = $this->assigned[$instance];
        unset($this->assigned[$instance], $this->taken[$id]);
    }
}
