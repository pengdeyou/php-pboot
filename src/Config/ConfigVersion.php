<?php

declare(strict_types=1);

namespace Pboot\Config;

/**
 * 配置版本号 —— 行为规范 X15~X16 ✓。
 *
 * <p>内容哈希 ✓ —— 内容没变版本就不变 ✓ —— 顺序不同也算没变 ✓。</p>
 */
final class ConfigVersion
{
    /**
     * 算一份配置的版本号 ✓（内容哈希 ✓）。
     *
     * @param array<string, string> $values 配置表 ✓
     *
     * @return string 版本号 ✓
     */
    public static function of(array $values): string
    {
        $keys = array_keys($values);
        sort($keys);
        $context = hash_init('sha256');
        foreach ($keys as $key) {
            hash_update($context, $key . "\0" . $values[$key] . "\0");
        }
        return substr(hash_final($context), 0, 16);
    }
}
