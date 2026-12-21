<?php

declare(strict_types=1);

namespace Pboot\Resilience;

/**
 * 并发隔离舱 —— 行为规范 M12~M13 ✓。
 *
 * <p>舱满 → <strong>直接拒绝</strong> ✓ 而不是排队等 ✓（保护下游 ✓）。</p>
 */
final class Bulkhead
{
    /** 最大并发数 ✓（M12 ✓）。 */
    private int $limit;

    /** 当前占用数 ✓。 */
    private int $inUse = 0;

    /**
     * @param int $limit 最大并发数 ✓
     */
    public function __construct(int $limit = 1)
    {
        $this->limit = $limit > 0 ? $limit : 1;
    }

    /**
     * 占一个位 ✓（M12 ✓ 满员时返回 false ✓）。
     */
    public function acquire(): bool
    {
        if ($this->inUse >= $this->limit) {
            return false;
        }
        $this->inUse++;
        return true;
    }

    /**
     * 归还一个位 ✓（M13 ✓ **不会变成负数** ✓）。
     */
    public function release(): void
    {
        if ($this->inUse > 0) {
            $this->inUse--;
        }
    }

    /** 当前占用数 ✓。 */
    public function inUse(): int
    {
        return $this->inUse;
    }

    /** 最大并发数 ✓。 */
    public function limit(): int
    {
        return $this->limit;
    }
}
