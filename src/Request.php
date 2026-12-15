<?php

declare(strict_types=1);

namespace Hboot;

use Hboot\Exception\HttpException;

/**
 * 请求对象。
 *
 * <p>对应 FastAPI 的 {@code Request}：承载路径参数、查询参数、请求体与请求头。
 * {@see fromGlobals()} 会按 Content-Type 自动解析请求体（JSON 直接解码）。</p>
 */
final class Request
{
    /**
     * @param array<string, mixed> $pathParams 路径参数（从路由模板解析）
     * @param array<string, mixed> $queryParams 查询参数
     * @param array<string, mixed> $body 请求体（已解码）
     * @param array<string, string> $headers 请求头
     * @param array<string, string> $cookies Cookie
     * @param string $rawBody 原始请求体
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $pathParams = [],
        public readonly array $queryParams = [],
        public readonly array $body = [],
        public readonly array $headers = [],
        public readonly array $cookies = [],
        public readonly string $rawBody = '',
        public readonly Context $context = new Context(),
    ) {
    }

    /**
     * 从 PHP 超全局变量构造请求，并自动解析请求体。
     *
     * <p>请求体按 Content-Type 解析：{@code application/json} 走 JSON 解码，
     * {@code application/x-www-form-urlencoded} / {@code multipart/form-data} 走表单。
     * JSON 非法时抛 400。</p>
     */
    public static function fromGlobals(): self
    {
        $server = $_SERVER;
        $method = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));
        $uri = (string) ($server['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';

        $headers = self::headersFromServer($server);
        $raw = (string) (file_get_contents('php://input') ?: '');
        [$body, $raw] = self::parseBody($raw, $headers['Content-Type'] ?? '', $_POST);

        return new self($method, $path, [], $_GET, $body, $headers, $_COOKIE, $raw);
    }

    /**
     * 从显式数据构造请求（便于测试与 CLI 场景）。
     *
     * @param array<string, mixed> $server
     * @param array<string, mixed> $query
     * @param array<string, string> $cookies
     */
    public static function fromArray(
        string $method,
        string $path,
        array $server = [],
        array $query = [],
        array $cookies = [],
        string $rawBody = '',
    ): self {
        $headers = self::headersFromServer($server);
        [$body, $raw] = self::parseBody($rawBody, $headers['Content-Type'] ?? '', $_POST);

        return new self(strtoupper($method), $path, [], $query, $body, $headers, $cookies, $raw);
    }

    /**
     * 从 Swoole 的请求对象构造。
     *
     * <p>{@code \Swoole\Http\Request} 暴露 {@code server} / {@code get} / {@code post} /
     * {@code header} / {@code cookie} 几个字段，这里按鸭子类型读取，
     * 不强制依赖 ext-swoole。</p>
     */
    public static function fromSwoole(object $raw): self
    {
        $server = (array) ($raw->server ?? []);
        $method = strtoupper((string) ($raw->server['request_method'] ?? 'GET'));
        $uri = (string) ($raw->server['request_uri'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';

        $headers = [];
        foreach ((array) ($raw->header ?? []) as $name => $value) {
            $headers[(string) $name] = (string) $value;
        }

        $query = [];
        foreach ((array) ($raw->get ?? []) as $key => $value) {
            $query[(string) $key] = $value;
        }

        $rawBody = (string) ($raw->body ?? '');
        $body = (array) ($raw->post ?? []);
        if ($rawBody !== '' && ($headers['Content-Type'] ?? '') !== '') {
            $decoded = json_decode($rawBody, true);
            if (is_array($decoded)) {
                $body = $decoded;
            }
        }

        $cookies = [];
        foreach ((array) ($raw->cookie ?? []) as $key => $value) {
            $cookies[(string) $key] = (string) $value;
        }

        return new self($method, $path, [], $query, $body, $headers, $cookies, $rawBody);
    }

    /**
     * 从 Workerman 的请求对象构造。
     *
     * <p>{@code \Workerman\Protocols\Http\Request} 暴露 {@code method} / {@code uri} /
     * {@code queryString} / {@code get} / {@code post} / {@code header} / {@code cookie}。</p>
     */
    public static function fromWorkerman(object $raw): self
    {
        $method = strtoupper((string) ($raw->method ?? 'GET'));
        $uri = (string) ($raw->uri ?? '/');
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';

        $headers = [];
        foreach ((array) ($raw->header ?? []) as $name => $value) {
            $headers[(string) $name] = (string) $value;
        }

        $query = (array) ($raw->get ?? []);
        if (isset($raw->queryString) && $raw->queryString !== '') {
            parse_str((string) $raw->queryString, $parsed);
            $query = $parsed + $query;
        }

        $rawBody = '';
        $body = (array) ($raw->post ?? []);
        if (method_exists($raw, 'getBody')) {
            $rawBody = (string) $raw->getBody();
            if ($rawBody !== '') {
                $decoded = json_decode($rawBody, true);
                $body = is_array($decoded) ? $decoded : $body;
            }
        }

        $cookies = [];
        foreach ((array) ($raw->cookie ?? []) as $key => $value) {
            $cookies[(string) $key] = (string) $value;
        }

        return new self($method, $path, [], $query, $body, $headers, $cookies, $rawBody);
    }

    /**
     * 从 {@code $_SERVER} 提取请求头。
     *
     * @param array<string, mixed> $server
     * @return array<string, string>
     */
    private static function headersFromServer(array $server): array
    {
        $headers = [];
        foreach ($server as $key => $value) {
            $key = (string) $key;
            if (str_starts_with($key, 'HTTP_')) {
                $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($key, 5)))));
                $headers[$name] = (string) $value;
            }
        }
        if (isset($server['CONTENT_TYPE'])) {
            $headers['Content-Type'] = (string) $server['CONTENT_TYPE'];
        }
        if (isset($server['CONTENT_LENGTH'])) {
            $headers['Content-Length'] = (string) $server['CONTENT_LENGTH'];
        }
        return $headers;
    }

    /**
     * 解析请求体。
     *
     * @param array<string, mixed> $post 表单数据
     * @return array{0: array<string, mixed>, 1: string} 解码后的请求体与原始报文
     * @throws HttpException JSON 非法（400）
     */
    private static function parseBody(string $raw, string $contentType, array $post): array
    {
        if ($raw === '') {
            return [$post, ''];
        }

        $type = strtolower(trim(explode(';', $contentType)[0]));
        if ($type === 'application/json' || str_ends_with($type, '+json')) {
            try {
                $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new HttpException(400, 'JSON 解析失败：' . $e->getMessage());
            }
            if (!is_array($decoded)) {
                throw new HttpException(400, 'JSON 请求体必须是对象或数组');
            }
            return [$decoded, $raw];
        }

        // 非 JSON：按表单处理
        $parsed = [];
        parse_str($raw, $parsed);
        return [$parsed !== [] ? $parsed : $post, $raw];
    }

    /** 请求上下文（每请求一个）。 */
    public function context(): Context
    {
        return $this->context;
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
