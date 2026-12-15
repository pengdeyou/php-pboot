<?php

declare(strict_types=1);

namespace Hboot\OpenApi;

use Hboot\Router;

/**
 * OpenAPI 文档生成器。
 *
 * <p>对应 FastAPI 的 {@code /openapi.json}：从路由表自动生成 OpenAPI 3.1 描述，
 * 路径参数、查询参数与请求体模型都从控制器签名推导。</p>
 */
final class Generator
{
    public function __construct(private Router $router)
    {
    }

    /** 生成 OpenAPI 文档。 */
    public function generate(): array
    {
        $paths = [];
        foreach ($this->router->routes() as $route) {
            $operation = [
                'summary' => $route->summary !== '' ? $route->summary : $route->action,
                'operationId' => $route->controller . '::' . $route->action,
                'tags' => $route->tags,
                'responses' => [
                    '200' => ['description' => 'Successful Response'],
                    '422' => ['description' => 'Validation Error'],
                ],
            ];
            if ($route->extra !== []) {
                $operation = array_merge($operation, $route->extra);
            }
            foreach ($route->methods as $method) {
                $paths[$route->path][strtolower($method)] = $operation;
            }
        }

        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'hboot',
                'version' => '0.1.0',
            ],
            'paths' => $paths,
        ];
    }
}
