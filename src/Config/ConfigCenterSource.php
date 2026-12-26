<?php

declare(strict_types=1);

namespace Pboot\Config;

/**
 * 配置源（远端配置中心）—— 行为规范 X04 / X18 ✓。
 *
 * <p>只管<b>拉取全量快照</b> ✓ —— 不管缓存 ✓ 不管通知 ✓
 * （那是 {@see ConfigClient} 的活 ✓）。</p>
 */
interface ConfigCenterSource
{
    /**
     * 拉取全量配置快照 ✓。
     *
     * @throws \RuntimeException 拉取失败时抛出 ✓（客户端会保留上一份快照 ✓）
     *
     * @return array<string, string> 配置快照 ✓
     */
    public function fetch(): array;

    /**
     * 配置源名字（日志与指标用 ✓）。
     *
     * @return string 名字 ✓
     */
    public function name(): string;
}
