<?php

declare(strict_types=1);

namespace Pboot\Config;

/**
 * 环境变量配置源 —— 行为规范 X18 ✓。
 *
 * <p>键的规则 ✓：{@code {前缀}{环境变量名}} ✓ —— 大小写<b>保持原样</b> ✓。</p>
 */
final class EnvConfigCenterSource implements ConfigCenterSource
{
    /**
     * @param string              $prefix 键前缀 ✓
     * @param ?list<string>       $names  限定要读的环境变量名（null = 全读 ✓）
     */
    public function __construct(
        private readonly string $prefix = '',
        private readonly ?array $names = null,
    ) {
    }

    public function fetch(): array
    {
        if ($this->names !== null && $this->names !== []) {
            $result = [];
            foreach ($this->names as $name) {
                $value = getenv($name);
                if ($value !== false) {
                    $result[$name] = $value;
                }
            }
            return $result;
        }
        $result = [];
        foreach ($_ENV as $key => $value) {
            if ($this->prefix !== '' && !str_starts_with((string) $key, $this->prefix)) {
                continue;
            }
            $result[(string) $key] = (string) $value;
        }
        if ($result === []) {
            // $_ENV 可能被禁用 ✓ —— 退回 getenv 遍历 ✓
            foreach (getenv() as $key => $value) {
                if ($this->prefix !== '' && !str_starts_with((string) $key, $this->prefix)) {
                    continue;
                }
                $result[(string) $key] = (string) $value;
            }
        }
        return $result;
    }

    public function name(): string
    {
        return 'env';
    }
}
