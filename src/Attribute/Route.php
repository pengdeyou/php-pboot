<?php

declare(strict_types=1);

namespace Hboot\Attribute;

/**
 * 路由属性。
 *
 * <p>对应 FastAPI 的装饰器 {@code @app.get("/items/{item_id}")}：
 * 在 PHP 里用属性表达同一件事，控制器方法上写一次即可注册路由。</p>
 *
 * <pre>{@code
 * #[Get('/items/{item_id}')]
 * public function item(string $item_id): Item { ... }
 * }</pre>
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
class Route
{
    /**
     * @param string[] $methods HTTP 方法
     * @param string[] $tags 分组标签
     * @param array<string, mixed> $extra 额外的 OpenAPI 扩展信息
     */
    public function __construct(
        public readonly string $path,
        public readonly array $methods = ['GET'],
        public readonly string $summary = '',
        public readonly array $tags = [],
        public readonly array $extra = [],
    ) {
    }
}
