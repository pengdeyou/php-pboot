<?php

declare(strict_types=1);

namespace Pboot\Testing;

use Pboot\Response;

/**
 * 测试响应。
 *
 * <p>链式断言，失败时抛出 {@see AssertionFailed}，
 * 信息里带上实际状态码 / 响应体，方便定位。</p>
 */
final class TestResponse
{
    public function __construct(private readonly Response $response)
    {
    }

    /** 原始响应对象。 */
    public function raw(): Response
    {
        return $this->response;
    }

    /** 状态码。 */
    public function status(): int
    {
        return $this->response->status;
    }

    /** 响应体字符串。 */
    public function body(): string
    {
        return $this->response->body();
    }

    /** 响应体（JSON 解码）。 */
    public function json(): array
    {
        $decoded = json_decode($this->body(), true);
        return is_array($decoded) ? $decoded : [];
    }

    /** 响应头。 */
    public function header(string $name): ?string
    {
        foreach ($this->response->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }
        return null;
    }

    /** 断言状态码。 */
    public function assertStatus(int $expected): self
    {
        self::count();
        if ($this->status() !== $expected) {
            throw new AssertionFailed(sprintf(
                "期望状态码 %d，实际 %d\n响应体：%s",
                $expected,
                $this->status(),
                $this->body()
            ));
        }
        return $this;
    }

    /** 断言 2xx。 */
    public function assertOk(): self
    {
        return $this->assertStatus(200);
    }

    /** 断言响应体包含指定 JSON 字段（子集匹配，数组按顺序逐项比对）。 */
    public function assertJson(array $expected): self
    {
        self::count();
        $actual = $this->json();
        foreach ($expected as $key => $value) {
            if (!array_key_exists($key, $actual)) {
                throw new AssertionFailed(sprintf(
                    "响应体缺少字段 %s\n期望：%s\n实际：%s",
                    $key,
                    json_encode($expected, JSON_UNESCAPED_UNICODE),
                    json_encode($actual, JSON_UNESCAPED_UNICODE)
                ));
            }
            if (is_array($value) && is_array($actual[$key])) {
                self::assertSubset($value, $actual[$key], $key);
                continue;
            }
            if ($actual[$key] !== $value) {
                throw new AssertionFailed(sprintf(
                    "字段 %s 不匹配：期望 %s，实际 %s",
                    $key,
                    json_encode($value, JSON_UNESCAPED_UNICODE),
                    json_encode($actual[$key], JSON_UNESCAPED_UNICODE)
                ));
            }
        }
        return $this;
    }

    /**
     * 断言 JSON 中某个路径的值。
     *
     * <p>路径用点号，支持数组下标：{@code 'data.items.0.id'}。</p>
     */
    public function assertJsonPath(string $path, mixed $expected): self
    {
        self::count();
        $value = $this->json();
        foreach (explode('.', $path) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                throw new AssertionFailed(sprintf(
                    "JSON 路径 %s 不存在\n响应体：%s",
                    $path,
                    $this->body()
                ));
            }
            $value = $value[$segment];
        }

        if ($value !== $expected) {
            throw new AssertionFailed(sprintf(
                "JSON 路径 %s 不匹配：期望 %s，实际 %s",
                $path,
                json_encode($expected, JSON_UNESCAPED_UNICODE),
                json_encode($value, JSON_UNESCAPED_UNICODE)
            ));
        }
        return $this;
    }

    /** 断言响应头。 */
    public function assertHeader(string $name, string $expected): self
    {
        self::count();
        $actual = $this->header($name);
        if ($actual !== $expected) {
            throw new AssertionFailed(sprintf(
                "响应头 %s 不匹配：期望 %s，实际 %s",
                $name,
                $expected,
                $actual ?? '(未设置)'
            ));
        }
        return $this;
    }

    /** 断言响应体包含某段文本。 */
    public function assertSee(string $needle): self
    {
        self::count();
        if (!str_contains($this->body(), $needle)) {
            throw new AssertionFailed(sprintf(
                "响应体未包含 %s\n实际：%s",
                $needle,
                $this->body()
            ));
        }
        return $this;
    }

    /**
     * 在 PHPUnit 环境下把链式断言计入断言数（否则 PHPUnit 会报 risky）。
     */
    private static function count(): void
    {
        if (class_exists(\PHPUnit\Framework\Assert::class)) {
            \PHPUnit\Framework\Assert::assertTrue(true);
        }
    }

    /**
     * 递归子集比对。
     *
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $actual
     */
    private static function assertSubset(array $expected, array $actual, string $prefix): void
    {
        foreach ($expected as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
            if (!array_key_exists($key, $actual)) {
                throw new AssertionFailed("响应体缺少字段 {$path}");
            }
            if (is_array($value) && is_array($actual[$key])) {
                self::assertSubset($value, $actual[$key], $path);
                continue;
            }
            if ($actual[$key] !== $value) {
                throw new AssertionFailed(sprintf(
                    "字段 %s 不匹配：期望 %s，实际 %s",
                    $path,
                    json_encode($value, JSON_UNESCAPED_UNICODE),
                    json_encode($actual[$key], JSON_UNESCAPED_UNICODE)
                ));
            }
        }
    }
}
