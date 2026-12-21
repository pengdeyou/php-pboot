<?php

declare(strict_types=1);

namespace Pboot\Distributed;

/**
 * 锁的句柄 ✓ —— 行为规范 D02 ✓。
 *
 * <p>释放通过句柄 ✓（**恰好一次** ✓ 重复释放是**无操作** ✓ 不抛错 ✓）。</p>
 */
final class LockHandle
{
    private bool $released = false;

    public function __construct(
        private readonly MemoryLock $lock,
        private readonly string $key,
        private readonly string $token,
    ) {
    }

    /** 锁的键 ✓。 */
    public function key(): string
    {
        return $this->key;
    }

    /**
     * 释放锁 ✓（D02 ✓ —— **恰好一次** ✓ 重复释放无操作 ✓）。
     */
    public function unlock(): void
    {
        if ($this->released) {
            // D02：重复释放**无操作** ✓ 不抛错 ✓
            return;
        }
        $this->released = true;
        $this->lock->release($this->key, $this->token);
    }
}
