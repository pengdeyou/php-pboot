<?php

declare(strict_types=1);

namespace Pboot;

/**
 * API 路由组。
 *
 * <p>对应 FastAPI 的 {@code APIRouter}：带前缀与标签的一组路由，
 * 可以整体挂到应用上，也可以互相嵌套。</p>
 *
 * <pre>{@code
 * $api = new ApiRouter(prefix: '/api/v1', tags: ['商品']);
 *
 * $api->get('/items', [ItemController::class, 'index'], summary: '列表');
 * $api->post('/items', [ItemController::class, 'create']);
 *
 * $app->includeRouter($api);
 * }</pre>
 */
final class ApiRouter
{
    /** @var array<int, array{methods: string[], path: string, handler: array{0: class-string, 1: string}, summary: string, tags: string[], extra: array<string, mixed>}> */
    private array $pending = [];

    /**
     * @param string $prefix 路径前缀
     * @param string[] $tags 分组标签（进 OpenAPI）
     */
    public function __construct(
        private readonly string $prefix = '',
        private readonly array $tags = [],
    ) {
    }

    /** 路径前缀。 */
    public function getPrefix(): string
    {
        return $this->prefix;
    }

    /** 分组标签。 */
    public function getTags(): array
    {
        return $this->tags;
    }

    /** 登记的路由数。 */
    public function count(): int
    {
        return count($this->pending);
    }

    /** GET 路由。 */
    public function get(string $path, array $handler, string $summary = ''): self
    {
        return $this->register(['GET'], $path, $handler, $summary);
    }

    /** POST 路由。 */
    public function post(string $path, array $handler, string $summary = ''): self
    {
        return $this->register(['POST'], $path, $handler, $summary);
    }

    /** PUT 路由。 */
    public function put(string $path, array $handler, string $summary = ''): self
    {
        return $this->register(['PUT'], $path, $handler, $summary);
    }

    /** PATCH 路由。 */
    public function patch(string $path, array $handler, string $summary = ''): self
    {
        return $this->register(['PATCH'], $path, $handler, $summary);
    }

    /** DELETE 路由。 */
    public function delete(string $path, array $handler, string $summary = ''): self
    {
        return $this->register(['DELETE'], $path, $handler, $summary);
    }

    /**
     * 登记路由。
     *
     * @param string[] $methods HTTP 方法
     * @param array{0: class-string, 1: string} $handler 控制器类名与方法名
     * @param array<string, mixed> $extra 额外的 OpenAPI 扩展信息
     */
    public function register(
        array $methods,
        string $path,
        array $handler,
        string $summary = '',
        array $extra = [],
    ): self {
        $this->pending[] = [
            'methods' => $methods,
            'path' => self::joinPath($this->prefix, $path),
            'handler' => $handler,
            'summary' => $summary,
            'tags' => $this->tags,
            'extra' => $extra,
        ];
        return $this;
    }

    /**
     * 嵌套另一个路由组。
     *
     * <p>子组的路径会拼在当前组前缀之后，标签合并。</p>
     */
    public function include(ApiRouter $router, string $prefix = ''): self
    {
        foreach ($router->pending as $route) {
            $this->pending[] = [
                'methods' => $route['methods'],
                'path' => self::joinPath($this->prefix, self::joinPath($prefix, $route['path'])),
                'handler' => $route['handler'],
                'summary' => $route['summary'],
                'tags' => array_values(array_unique([...$this->tags, ...$route['tags']])),
                'extra' => $route['extra'],
            ];
        }
        return $this;
    }

    /**
     * 待登记的路由（供应用解析控制器实例）。
     *
     * @return array<int, array{methods: string[], path: string, handler: array{0: class-string, 1: string}, summary: string, tags: string[], extra: array<string, mixed>}>
     */
    public function pending(): array
    {
        return $this->pending;
    }

    /**
     * 拼接路径（规范化斜杠）。
     */
    public static function joinPath(string ...$parts): string
    {
        $path = '';
        foreach ($parts as $part) {
            if ($part === '' || $part === '/') {
                continue;
            }
            $path .= '/' . trim($part, '/');
        }
        return $path === '' ? '/' : $path;
    }
}
