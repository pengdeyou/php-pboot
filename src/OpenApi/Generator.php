<?php

declare(strict_types=1);

namespace Hboot\OpenApi;

use Hboot\Model;
use Hboot\Route;
use Hboot\Router;

/**
 * OpenAPI 文档生成器。
 *
 * <p>对应 FastAPI 的 {@code /openapi.json}：从路由表自动生成 OpenAPI 3.1 描述，
 * 路径参数、查询参数、请求体模型、响应模型与字段约束都从控制器签名推导。</p>
 */
final class Generator
{
    /** @var array<class-string, array<string, mixed>> 已生成的模型 schema */
    private array $schemas = [];

    public function __construct(private Router $router)
    {
    }

    /** 生成 OpenAPI 文档。 */
    public function generate(): array
    {
        $this->schemas = [];
        $paths = [];

        foreach ($this->router->routes() as $route) {
            $operation = [
                'summary' => $route->summary !== '' ? $route->summary : $route->action,
                'operationId' => $route->controller . '::' . $route->action,
                'tags' => $route->tags,
                'parameters' => $this->parameters($route),
                'responses' => $this->responses($route),
            ];

            $requestBody = $this->requestBody($route);
            if ($requestBody !== null) {
                $operation['requestBody'] = $requestBody;
            }

            if ($route->extra !== []) {
                $operation = array_merge($operation, $route->extra);
            }

            foreach ($route->methods as $method) {
                $paths[$route->path][strtolower($method)] = $operation;
            }
        }

        $document = [
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'hboot',
                'version' => '0.1.0',
            ],
            'paths' => $paths,
        ];

        if (count($this->schemas) > 0) {
            $document['components'] = ['schemas' => $this->schemas];
        }

        return $document;
    }

    /**
     * 路径参数与查询参数。
     *
     * @return array<int, array<string, mixed>>
     */
    private function parameters(Route $route): array
    {
        $parameters = [];
        $pathNames = [];

        // 路径参数：从模板里取
        if (preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', $route->path, $matches) > 0) {
            $pathNames = $matches[1];
            foreach ($pathNames as $name) {
                $parameters[] = [
                    'name' => $name,
                    'in' => 'path',
                    'required' => true,
                    'schema' => ['type' => 'string'],
                ];
            }
        }

        // 查询参数：从方法签名推
        foreach ($route->params as $param) {
            if ($param['kind'] !== 'query' || in_array($param['name'], $pathNames, true)) {
                continue;
            }
            $parameters[] = [
                'name' => $param['name'],
                'in' => 'query',
                'required' => !$param['nullable'] && !$param['hasDefault'],
                'schema' => ['type' => self::jsonType($param['type'])],
            ];
        }

        return $parameters;
    }

    /**
     * 请求体。
     *
     * @return array<string, mixed>|null
     */
    private function requestBody(Route $route): ?array
    {
        foreach ($route->params as $param) {
            if ($param['kind'] === 'body') {
                // array / iterable 体参数：没有具体 schema，用通用对象
                return [
                    'required' => true,
                    'content' => [
                        'application/json' => [
                            'schema' => ['type' => 'object', 'additionalProperties' => true],
                        ],
                    ],
                ];
            }
            if ($param['kind'] !== 'model' || $param['type'] === null) {
                continue;
            }
            $class = $param['type'];
            $this->collectSchema($class);
            return [
                'required' => true,
                'content' => [
                    'application/json' => [
                        'schema' => ['$ref' => '#/components/schemas/' . $class::schemaName()],
                    ],
                ],
            ];
        }
        return null;
    }

    /**
     * 响应。
     *
     * @return array<string|int, array<string, mixed>>
     */
    private function responses(Route $route): array
    {
        $responses = [
            '200' => ['description' => 'Successful Response'],
            '422' => [
                'description' => 'Validation Error',
                'content' => [
                    'application/json' => [
                        'schema' => [
                            'type' => 'object',
                            'properties' => [
                                'detail' => ['type' => 'array', 'items' => ['type' => 'object']],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $returnType = $route->returnType;
        if ($returnType !== null && is_subclass_of($returnType, Model::class)) {
            $this->collectSchema($returnType);
            $responses['200']['content'] = [
                'application/json' => [
                    'schema' => ['$ref' => '#/components/schemas/' . $returnType::schemaName()],
                ],
            ];
        }

        return $responses;
    }

    /**
     * 收集模型 schema（含嵌套）。
     *
     * @param class-string<Model> $class
     */
    private function collectSchema(string $class): void
    {
        // key 用短类名，与 $ref（#/components/schemas/短类名）保持一致
        $name = $class::schemaName();
        if (isset($this->schemas[$name])) {
            return;
        }
        $this->schemas[$name] = []; // 占位，避免循环引用无限递归
        $this->schemas[$name] = $class::jsonSchema();
    }

    /** PHP 类型 → JSON Schema 类型。 */
    private static function jsonType(?string $typeName): string
    {
        return match ($typeName) {
            'int' => 'integer',
            'float' => 'float',
            'bool' => 'boolean',
            'array', 'iterable' => 'array',
            default => 'string',
        };
    }
}
