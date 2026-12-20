<?php

declare(strict_types=1);

namespace Pboot\Attribute;

/**
 * 表单来源（行为规范 W10 ✓）。
 *
 * <p>W10 的五种来源里 form 与 json 都是「请求体」✓ 但语义不同 ✓：
 * json 的空值**会**覆盖已有值 ✓，表单的空值**不覆盖** ✓
 * —— 所以要分开取 ✓ 走不同的绑定分支 ✓。</p>
 *
 * <pre>{@code
 * #[Form]
 * public string $username,
 * }</pre>
 */
#[\Attribute(\Attribute::TARGET_PARAMETER)]
final class Form
{
    /**
     * @param string|null $name 字段名（不给则用参数名 ✓）
     */
    public function __construct(
        public readonly ?string $name = null,
    ) {
    }
}
