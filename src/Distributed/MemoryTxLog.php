<?php

declare(strict_types=1);

namespace Pboot\Distributed;

/**
 * 事务日志（进程内实现）—— 行为规范 D12 ✓。
 *
 * <p>每个阶段都记 ✓（try / confirm / cancel / committed ✓）·
 * 按 txID 归集 ✓ · **只追加** ✓（不修改历史 ✓）。</p>
 */
final class MemoryTxLog
{
    /** @var array<string, array<int, string>> */
    private array $entries = [];

    /**
     * 追加一条 ✓（D12 ✓ —— 只追加 ✓）。
     */
    public function append(string $txId, string $entry): void
    {
        $this->entries[$txId][] = $entry;
    }

    /**
     * 某事务的全部日志 ✓（D12 ✓）。
     *
     * @return array<int, string>
     */
    public function entries(string $txId): array
    {
        return $this->entries[$txId] ?? [];
    }

    /** 清空 ✓（测试用 ✓）。 */
    public function reset(): void
    {
        $this->entries = [];
    }
}
