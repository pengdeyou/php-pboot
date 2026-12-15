<?php

declare(strict_types=1);

namespace Pboot\Attribute;

/**
 * 依赖注入标记。
 *
 * <p>对应 FastAPI 的 {@code Depends()}：标注在控制器方法的参数上，
 * 框架按类型（或显式指定的类）从容器里解析依赖并注入。</p>
 *
 * <pre>{@code
 * #[Post('/items')]
 * public function create(Item $item, #[Depends(Repo::class)] Repo $repo): Item { ... }
 * }</pre>
 */
#[\Attribute(\Attribute::TARGET_PARAMETER)]
final class Depends
{
    /**
     * @param class-string|null $target 依赖类型（默认取参数的类型提示）
     */
    public function __construct(
        public readonly ?string $target = null,
    ) {
    }
}
