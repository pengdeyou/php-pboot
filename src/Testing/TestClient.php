<?php

declare(strict_types=1);

namespace Pboot\Testing;

use Pboot\Application;
use Pboot\Request;

/**
 * 测试客户端。
 *
 * <p>直接向应用发请求，不必起真实 HTTP 服务 —— 单元测试与接口测试都方便。</p>
 *
 * <pre>{@code
 * $client = new TestClient($app);
 *
 * $client->get('/items/1')
 *     ->assertStatus(200)
 *     ->assertJson(['id' => 1]);
 *
 * $client->postJson('/items', ['name' => '手机', 'qty' => 3])
 *     ->assertStatus(201);
 * }</pre>
 */
final class TestClient
{
    /** @var array<string, string> 默认请求头 */
    private array $headers = [];

    /** @var array<string, mixed> 默认查询参数 */
    private array $query = [];

    public function __construct(private readonly Application $app)
    {
    }

    /**
     * 设置默认请求头（后续请求都会带上）。
     */
    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    /**
     * 设置默认查询参数。
     */
    public function withQuery(array $query): self
    {
        $this->query = $query + $this->query;
        return $this;
    }

    /** GET 请求。 */
    public function get(string $path, array $query = []): TestResponse
    {
        return $this->request('GET', $path, $query);
    }

    /** POST 请求（表单 / 数组体）。 */
    public function post(string $path, array $body = [], array $query = []): TestResponse
    {
        return $this->request('POST', $path, $query, $body, ['Content-Type' => 'application/x-www-form-urlencoded']);
    }

    /** POST 请求（JSON 体）。 */
    public function postJson(string $path, mixed $body = [], array $query = []): TestResponse
    {
        return $this->request('POST', $path, $query, $body, ['Content-Type' => 'application/json']);
    }

    /** PUT 请求（JSON 体）。 */
    public function putJson(string $path, mixed $body = [], array $query = []): TestResponse
    {
        return $this->request('PUT', $path, $query, $body, ['Content-Type' => 'application/json']);
    }

    /** PATCH 请求（JSON 体）。 */
    public function patchJson(string $path, mixed $body = [], array $query = []): TestResponse
    {
        return $this->request('PATCH', $path, $query, $body, ['Content-Type' => 'application/json']);
    }

    /** DELETE 请求。 */
    public function delete(string $path, array $query = []): TestResponse
    {
        return $this->request('DELETE', $path, $query);
    }

    /**
     * 发请求。
     *
     * @param array<string, mixed> $query 查询参数
     * @param mixed $body 请求体（数组且 Content-Type 是 JSON 时按 JSON 编码）
     * @param array<string, string> $headers 附加请求头
     */
    public function request(
        string $method,
        string $path,
        array $query = [],
        mixed $body = null,
        array $headers = [],
    ): TestResponse {
        $headers = $headers + $this->headers;
        $query = $query + $this->query;

        $rawBody = '';
        $decodedBody = [];
        if ($body !== null && $body !== []) {
            $contentType = $headers['Content-Type'] ?? 'application/json';
            if (str_contains($contentType, 'json')) {
                $rawBody = json_encode($body, JSON_UNESCAPED_UNICODE) ?: '';
                $decodedBody = is_array($body) ? $body : [];
            } else {
                $decodedBody = is_array($body) ? $body : [];
                $rawBody = http_build_query($decodedBody);
            }
        }

        $request = new Request(
            strtoupper($method),
            $path,
            [],
            $query,
            $decodedBody,
            $headers,
            [],
            $rawBody
        );

        return new TestResponse($this->app->handle($request));
    }
}
