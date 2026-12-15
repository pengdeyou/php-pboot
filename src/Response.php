<?php

declare(strict_types=1);

namespace Hboot;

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
     */
    public function __construct(
        public readonly mixed $body = null,
        public readonly int $status = 200,
        public readonly array $headers = [],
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

    /** 序列化后的响应体。 */
    public function body(): string
    {
        return Json::encode($this->body);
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
