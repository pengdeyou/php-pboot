<?php

declare(strict_types=1);

namespace Pboot;

use Pboot\Exception\HttpException;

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
     * @param bool $isJson 请求体是不是 JSON（行为规范 W10 ✓ —— form 与 json 语义不同 ✓）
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
        public readonly bool $isJson = false,
        public readonly ?\Closure $disconnectDetector = null,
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
        [$body, $raw, $isJson] = self::parseBody($raw, $headers['Content-Type'] ?? '', $_POST);

        return new self($method, $path, [], $_GET, $body, $headers, $_COOKIE, $raw, context: new Context(), isJson: $isJson);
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
        // 路径里带了查询串就拆出来（直接传完整 URL 的常见用法 ✓）
        // —— 否则路由匹配会拿 "/search?q=abc" 去比 ✗ 必然 404 ✓
        if (str_contains($path, '?')) {
            [$path, $queryString] = explode('?', $path, 2);
            parse_str($queryString, $parsed);
            $query = $parsed + $query;
        }

        $headers = self::headersFromServer($server);
        [$body, $raw, $isJson] = self::parseBody($rawBody, $headers['Content-Type'] ?? '', $_POST);

        return new self(strtoupper($method), $path, [], $query, $body, $headers, $cookies, $raw, context: new Context(), isJson: $isJson);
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
        $isJson = false;
        if ($rawBody !== '' && ($headers['Content-Type'] ?? '') !== '') {
            $decoded = json_decode($rawBody, true);
            if (is_array($decoded)) {
                $body = $decoded;
                $isJson = true;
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
        $isJson = false;
        if (method_exists($raw, 'getBody')) {
            $rawBody = (string) $raw->getBody();
            if ($rawBody !== '') {
                $decoded = json_decode($rawBody, true);
                if (is_array($decoded)) {
                    $body = $decoded;
                    $isJson = true;
                }
            }
        }

        $cookies = [];
        foreach ((array) ($raw->cookie ?? []) as $key => $value) {
            $cookies[(string) $key] = (string) $value;
        }

        return new self($method, $path, [], $query, $body, $headers, $cookies, $rawBody, context: new Context(), isJson: $isJson);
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
     * @return array{0: array<string, mixed>, 1: string, 2: bool} 解码后的请求体 / 原始报文 / 是不是 JSON ✓
     * @throws HttpException JSON 非法（400）
     */
    private static function parseBody(string $raw, string $contentType, array $post): array
    {
        if ($raw === '') {
            // 空体：表单请求按 $_POST 走 ✓ 其余按 JSON 体但为空 ✓
            return [$post, '', false];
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
            return [$decoded, $raw, true];
        }

        // 非 JSON：按表单处理（行为规范 W10 ✓ —— 表单与 json 分开标记 ✓）
        $parsed = [];
        parse_str($raw, $parsed);
        return [$parsed !== [] ? $parsed : $post, $raw, false];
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

    /**
     * 表单字段（行为规范 W10 ✓）。
     *
     * <p>表单来源的空值**不覆盖**已有值 ✓ —— 这一点由绑定层处理 ✓
     * （剔除空字段后交给模型，模型走默认值分支 ✓）。</p>
     */
    public function formParam(string $name, mixed $default = null): mixed
    {
        return $this->body[$name] ?? $default;
    }

    /** JSON 字段（行为规范 W10 ✓）。 */
    public function jsonParam(string $name, mixed $default = null): mixed
    {
        return $this->body[$name] ?? $default;
    }

    /** 请求体是不是 JSON（行为规范 W10 ✓）。 */
    public function isJson(): bool
    {
        return $this->isJson;
    }

    /**
     * 客户端是否已断开（行为规范 W23 ✓）。
     *
     * <p>默认用 {@code connection_aborted()} ✓（PHP-FPM / CLI ✓）；
     * 常驻进程（Swoole / Workerman）注入自己的检测器 ✓。</p>
     */
    public function isDisconnected(): bool
    {
        if ($this->disconnectDetector !== null) {
            return (bool) ($this->disconnectDetector)($this);
        }
        if (function_exists('connection_aborted')) {
            return (bool) connection_aborted();
        }
        return false;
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
