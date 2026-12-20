<?php

declare(strict_types=1);

namespace Pboot;

/**
 * 响应写出器。
 *
 * <p>把 {@see Response} 落到 SAPI：状态行 + 响应头 + 响应体。
 * 无响应体的状态（204 / 304）与 HEAD 请求只写头不写体。</p>
 */
final class ResponseEmitter
{
    /** 不带响应体的状态码。 */
    private const BODYLESS_STATUS = [204, 304];

    /**
     * 生成完整响应报文（便于测试与日志）。
     */
    public function toRawMessage(Response $response, string $method = 'GET'): string
    {
        $lines = ['HTTP/1.1 ' . $response->status . ' ' . self::reasonPhrase($response->status)];
        foreach ($response->headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        if (!self::hasBody($response, $method) || $response->isStream()) {
            return implode("\r\n", $lines) . "\r\n\r\n";
        }
        return implode("\r\n", $lines) . "\r\n\r\n" . $response->body();
    }

    /**
     * 写出响应。
     */
    public function emit(Response $response, string $method = 'GET'): void
    {
        if (!headers_sent()) {
            http_response_code($response->status);
            foreach ($response->headers as $name => $value) {
                header($name . ': ' . $value, true);
            }
        }

        if (!self::hasBody($response, $method)) {
            return;
        }

        // 流式响应（SSE ✓ 行为规范 W18 ✓）：逐段写出并 flush ✓
        if ($response->isStream()) {
            /** @var callable(): iterable<string> $generator */
            $generator = $response->body;
            foreach ($generator() as $chunk) {
                echo $chunk;
                if (function_exists('ob_flush')) {
                    @ob_flush();
                }
                flush();
                // 客户端断开 → 停止推送 ✓（行为规范 W18 ✓）
                if (connection_aborted()) {
                    break;
                }
            }
            return;
        }

        echo $response->body();
    }

    /** 该响应是否有响应体。 */
    private static function hasBody(Response $response, string $method): bool
    {
        if (strtoupper($method) === 'HEAD') {
            return false;
        }
        return !in_array($response->status, self::BODYLESS_STATUS, true);
    }

    /** 状态码对应的标准短语。 */
    public static function reasonPhrase(int $status): string
    {
        return [
            200 => 'OK', 201 => 'Created', 204 => 'No Content',
            301 => 'Moved Permanently', 302 => 'Found', 304 => 'Not Modified',
            400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden',
            404 => 'Not Found', 405 => 'Method Not Allowed', 409 => 'Conflict',
            413 => 'Payload Too Large', 415 => 'Unsupported Media Type',
            422 => 'Unprocessable Entity', 429 => 'Too Many Requests',
            500 => 'Internal Server Error', 502 => 'Bad Gateway', 503 => 'Service Unavailable',
        ][$status] ?? 'Unknown';
    }
}
