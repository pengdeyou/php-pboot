<?php

declare(strict_types=1);

namespace Pboot;

/**
 * 响应对象。
 *
 * <p>对应 FastAPI 的 {@code JSONResponse}：状态码 + 头 + 负载，
 * 负载交给 {@see Json} 编码。</p>
 */
final class Response
{
    /**
     * @param array<string, string> $headers
     * @param bool $raw body 是否**原样输出**（静态文件 ✓ 不做 JSON 编码 ✓）
     */
    public function __construct(
        public readonly mixed $body = null,
        public readonly int $status = 200,
        public array $headers = [],
        public readonly bool $raw = false,
    ) {
    }

    /** JSON 响应。 */
    public static function json(mixed $body, int $status = 200, array $headers = []): self
    {
        return new self($body, $status, $headers + ['Content-Type' => 'application/json']);
    }

    /** 纯文本响应。 */
    public static function text(string $body, int $status = 200, array $headers = []): self
    {
        return new self($body, $status, $headers + ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /**
     * SSE 流式响应（行为规范 W18 ✓）。
     *
     * <p>body 传一个**生成器** ✓（每次 yield 一段文本 ✓）——
     * 响应器会逐段写出并 flush ✓ 客户端能实时收到 ✓。</p>
     *
     * <pre>{@code
     * return Response::sse(function () use ($events): Generator {
     *     foreach ($events as $event) {
     *         yield Sse::event($event['data'], (string) $event['id']);
     *         if (connection_aborted()) {   // 客户端断开 → 停止推送 ✓
     *             return;
     *         }
     *     }
     * });
     * }</pre>
     *
     * @param callable(): iterable<string> $generator 事件生成器 ✓
     * @param array<string, string> $headers 额外响应头 ✓
     */
    public static function sse(callable $generator, array $headers = []): self
    {
        return new self($generator, 200, $headers + [
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-cache',
            'Connection' => 'keep-alive',
            // 关掉 Nginx 缓冲 ✓ 否则事件会被攒着一起发 ✗
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /** 序列化后的响应体（流式响应返回空串 ✓ —— 内容由生成器产出 ✓）。 */
    public function body(): string
    {
        if (is_callable($this->body)) {
            return '';
        }
        if ($this->raw) {
            return (string) $this->body;
        }
        return Json::encode($this->body);
    }

    /**
     * 原始响应体（静态文件这类二进制 / 文本内容 ✓ 不做 JSON 编码 ✓）。
     *
     * @param string $body 内容 ✓
     * @param int $status 状态码 ✓
     * @param array<string, string> $headers 响应头 ✓
     */
    public static function raw(string $body, int $status = 200, array $headers = []): self
    {
        return new self($body, $status, $headers, true);
    }

    /** 是不是流式响应（SSE ✓）。 */
    public function isStream(): bool
    {
        return is_callable($this->body);
    }

    /** 完整响应报文。 */
    public function toString(): string
    {
        $headers = '';
        foreach ($this->headers as $name => $value) {
            $headers .= $name . ': ' . $value . "\r\n";
        }
        return 'HTTP/1.1 ' . $this->status . "\r\n" . $headers . "\r\n" . $this->body();
    }
}
