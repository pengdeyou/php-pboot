<?php

declare(strict_types=1);

namespace Pboot\Attribute;

/**
 * 字段约束。
 *
 * <p>对应 Pydantic 的 {@code Field(...)}：在模型属性上声明取值范围与格式约束，
 * 校验不过返回 422，错误体与 Pydantic 一致（loc / msg / type）。</p>
 *
 * <pre>{@code
 * class Item extends Model {
 *     #[Field(minLength: 1, maxLength: 50, description: '物品名称')]
 *     public string $name;
 *
 *     #[Field(ge: 0, le: 999)]
 *     public int $qty = 0;
 *
 *     #[Field(pattern: '/^\d{4}$/')]
 *     public ?string $code = null;
 * }
 * }</pre>
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class Field
{
    /**
     * @param int|null $minLength 字符串最小长度
     * @param int|null $maxLength 字符串最大长度
     * @param int|float|null $ge 大于等于
     * @param int|float|null $le 小于等于
     * @param int|float|null $gt 大于
     * @param int|float|null $lt 小于
     * @param string|null $pattern 正则（自动加分隔符）
     * @param array<int, mixed>|null $oneof 枚举值（取值必须在其中 ✓ 行为规范 W11 ✓）
     * @param bool|null $email 是否邮箱（行为规范 W11 ✓）
     * @param int|null $minItems 数组最少元素数
     * @param int|null $maxItems 数组最多元素数
     * @param string|null $description 字段说明（进 OpenAPI）
     * @param bool|null $required 是否必填（null = 按属性声明推断）
     */
    public function __construct(
        public readonly ?int $minLength = null,
        public readonly ?int $maxLength = null,
        public readonly int|float|null $ge = null,
        public readonly int|float|null $le = null,
        public readonly int|float|null $gt = null,
        public readonly int|float|null $lt = null,
        public readonly ?string $pattern = null,
        public readonly ?array $oneof = null,
        public readonly ?bool $email = null,
        public readonly ?int $minItems = null,
        public readonly ?int $maxItems = null,
        public readonly ?string $description = null,
        public readonly ?bool $required = null,
    ) {
    }

    /** 是否声明了任何约束。 */
    public function hasConstraints(): bool
    {
        return $this->minLength !== null
            || $this->maxLength !== null
            || $this->ge !== null
            || $this->le !== null
            || $this->gt !== null
            || $this->lt !== null
            || $this->pattern !== null
            || $this->oneof !== null
            || $this->email !== null
            || $this->minItems !== null
            || $this->maxItems !== null;
    }
}
