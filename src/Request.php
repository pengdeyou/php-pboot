<?php

declare(strict_types=1);

namespace Hboot;

/**
 * 请求对象。
 *
 * <p>对应 FastAPI 的 {@code Request}：承载路径参数、查询参数、请求体与请求头。</p>
 */
final class Request
{
    /**
     * @param array<string, mixed> $pathParams 路径参数（从路由模板解析）
     * @param array<string, mixed> $queryParams 查询参数
     * @param array<string, mixed> $body 请求体（已解码）
     * @param array<string, string> $headers 请求头
     * @param array<string, string> $cookies Cookie
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $pathParams = [],
        public readonly array $queryParams = [],
        public readonly array $body = [],
        public readonly array $headers = [],
        public readonly array $cookies = [],
    ) {
    }

    /** 路径参数。 */
    public function pathParam(string $name, mixed $default = null): mixed
    {
        return $this->pathParams[$name] ?? $default;
    }

    /** 查询参数。 */
    public function queryParam(string $name, mixed $default = null): mixed
    {
        return $this->queryParams[$name] ?? $default;
    }

    /** 请求体字段。 */
    public function bodyParam(string $name, mixed $default = null): mixed
    {
        return $this->body[$name] ?? $default;
    }

    /** 请求头（大小写不敏感）。 */
    public function header(string $name, ?string $default = null): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }
        return $default;
    }

    /** Cookie。 */
    public function cookie(string $name, ?string $default = null): ?string
    {
        return $this->cookies[$name] ?? $default;
    }
}
