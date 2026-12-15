<?php

declare(strict_types=1);

namespace Pboot;

/**
 * 运行期路由。
 *
 * <p>由控制器方法上的 {@see \Pboot\Attribute\Route} 属性转换而来。</p>
 */
final class Route
{
    /**
     * @param string[] $methods HTTP 方法
     * @param \Closure $handler 处理函数
     * @param class-string $controller 控制器类名
     * @param string[] $tags 分组标签
     * @param array<string, mixed> $extra 额外的 OpenAPI 扩展信息
     * @param array<int, array<string, mixed>> $params 预编译的参数元数据（避免每请求反射）
     * @param class-string|null $returnType 返回类型（进 OpenAPI 响应 schema）
     */
    public function __construct(
        public readonly string $path,
        public readonly array $methods,
        public readonly \Closure $handler,
        public readonly string $controller,
        public readonly string $action,
        public readonly string $summary = '',
        public readonly array $tags = [],
        public readonly array $extra = [],
        public readonly array $params = [],
        public readonly ?string $returnType = null,
    ) {
    }
}
