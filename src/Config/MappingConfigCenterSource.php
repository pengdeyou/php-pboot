<?php

declare(strict_types=1);

namespace Pboot\Config;

/**
 * 内存 / 静态配置源 —— 行为规范 X18 ✓（本地开发与单测用 ✓）。
 */
final class MappingConfigCenterSource implements ConfigCenterSource
{
    /** @var array<string, string> */
    private array $values;

    public function __construct(array $values = [], private readonly string $sourceName = 'memory')
    {
        $this->values = $values;
    }

    public function fetch(): array
    {
        return $this->values;
    }

    public function name(): string
    {
        return $this->sourceName;
    }

    /**
     * @param string $key   键 ✓
     * @param string $value 值 ✓
     */
    public function set(string $key, string $value): void
    {
        $this->values[$key] = $value;
    }

    /**
     * @param string $key 键 ✓
     */
    public function remove(string $key): void
    {
        unset($this->values[$key]);
    }
}
