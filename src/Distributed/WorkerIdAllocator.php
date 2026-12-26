<?php

declare(strict_types=1);

namespace Pboot\Distributed;

use RuntimeException;

/**
 * 机器 ID 分配器（接口）—— 行为规范 Y11~Y15 ✓。
 *
 * <p>多实例部署时<b>必须保证机器号不重复</b> ✓ —— 重复会撞 ID ✓。</p>
 */
interface WorkerIdAllocator
{
    /**
     * 给实例分配机器 ID ✓。
     *
     * @param string $instance 实例标识 ✓
     *
     * @throws RuntimeException 机器号耗尽时抛出 ✓（不能悄悄发重复的 ✓）
     *
     * @return int 机器 ID ✓（0~1023 ✓）
     */
    public function allocate(string $instance): int;

    /**
     * 释放实例占用的机器 ID ✓（实例下线要还回去 ✓ —— 否则机器号会被耗光 ✓）。
     *
     * @param string $instance 实例标识 ✓
     */
    public function release(string $instance): void;
}
