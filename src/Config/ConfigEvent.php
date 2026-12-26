<?php

declare(strict_types=1);

namespace Pboot\Config;

/**
 * 配置变更事件 —— 行为规范 X07 ✓。
 *
 * <p>与 Go / Java / Python 侧同语义 ✓ —— 家族规范 X01~X20 ✓。</p>
 */
final class ConfigEvent
{
    /** 新增 ✓。 */
    public const ADDED = 'added';

    /** 变更 ✓。 */
    public const UPDATED = 'updated';

    /** 删除 ✓（远端删掉了 key ✓ —— 本地回落默认值 ✓）。 */
    public const REMOVED = 'removed';

    /**
     * @param string $type     变更类型 ✓（added / updated / removed ✓）
     * @param string $key      键 ✓
     * @param string $value    新值 ✓（删除时为空串 ✓）
     * @param string $oldValue 旧值 ✓（新增时为空串 ✓）
     */
    public function __construct(
        public readonly string $type,
        public readonly string $key,
        public readonly string $value = '',
        public readonly string $oldValue = '',
    ) {
    }

    /**
     * @param string $key   键 ✓
     * @param string $value 新值 ✓
     *
     * @return self 新增事件 ✓
     */
    public static function added(string $key, string $value): self
    {
        return new self(self::ADDED, $key, $value);
    }

    /**
     * @param string $key      键 ✓
     * @param string $value    新值 ✓
     * @param string $oldValue 旧值 ✓
     *
     * @return self 变更事件 ✓
     */
    public static function updated(string $key, string $value, string $oldValue): self
    {
        return new self(self::UPDATED, $key, $value, $oldValue);
    }

    /**
     * @param string $key      键 ✓
     * @param string $oldValue 旧值 ✓
     *
     * @return self 删除事件 ✓
     */
    public static function removed(string $key, string $oldValue): self
    {
        return new self(self::REMOVED, $key, '', $oldValue);
    }
}
