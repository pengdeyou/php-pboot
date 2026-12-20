<?php

declare(strict_types=1);

namespace Pboot\Attribute;

/**
 * 请求头来源（行为规范 W10 ✓）。
 *
 * <p>W10 规定绑定有五种来源：path / query / header / form / json ✓。
 * path 与 query 靠「参数名」推断 ✓，header 与 form **必须显式声明** ✓
 * —— 否则 {@code $token} 到底是查询参数还是请求头就说不清了 ✓。</p>
 *
 * <pre>{@code
 * #[Header('X-Token')]
 * public string $token,
 * }</pre>
 */
#[\Attribute(\Attribute::TARGET_PARAMETER)]
final class Header
{
    /**
     * @param string|null $name 头名（不给则用参数名 ✓）
     */
    public function __construct(
        public readonly ?string $name = null,
    ) {
    }
}
