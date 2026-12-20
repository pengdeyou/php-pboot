<?php

declare(strict_types=1);

namespace Pboot\WebSocket;

use Pboot\Exception\HttpException;

/**
 * WebSocket 握手（RFC 6455 ✓ —— 行为规范 W19 ✓）。
 *
 * <p>规范要求 ✓：握手校验缺失（{@code Upgrade} / {@code Sec-WebSocket-Key} / 版本）
 * → **拒绝升级** ✓。</p>
 *
 * <p>这是**协议层** ✓：算出 accept 键 ✓ 校验请求头 ✓ 生成客户端握手报文 ✓
 * —— 不碰具体 SAPI ✓（Swoole / Workerman 拿到连接后自己发报文 ✓）。</p>
 */
final class Handshake
{
    /** 握手魔数（RFC 6455 ✓）。 */
    public const GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    /** 支持的协议版本 ✓（只认 13 ✓）。 */
    public const VERSION = '13';

    /**
     * 校验服务端的升级请求 ✓（不合法 → 抛 400 ✓ **拒绝升级** ✓）。
     *
     * @param array<string, mixed> $server $_SERVER 或等价的头数组 ✓
     * @throws HttpException 握手不合法（400 ✓）
     */
    public static function validateServerRequest(array $server): void
    {
        $upgrade = (string) ($server['HTTP_UPGRADE'] ?? $server['Upgrade'] ?? '');
        $connection = (string) ($server['HTTP_CONNECTION'] ?? $server['Connection'] ?? '');
        $key = (string) ($server['HTTP_SEC_WEBSOCKET_KEY'] ?? $server['Sec-WebSocket-Key'] ?? '');
        $version = (string) ($server['HTTP_SEC_WEBSOCKET_VERSION'] ?? $server['Sec-WebSocket-Version'] ?? '');

        if (strcasecmp($upgrade, 'websocket') !== 0) {
            throw new HttpException(400, '不是 WebSocket 升级请求（缺 Upgrade ✓）');
        }
        if (!str_contains(strtolower($connection), 'upgrade')) {
            throw new HttpException(400, 'Connection 头缺少 upgrade（✓）');
        }
        if ($key === '') {
            throw new HttpException(400, '缺少 Sec-WebSocket-Key（✓）');
        }
        if ($version !== self::VERSION) {
            throw new HttpException(400, 'WebSocket 版本必须是 13（收到 ' . $version . ' ✓）');
        }
    }

    /**
     * 算 accept 键 ✓。
     *
     * @param string $key 客户端给的 {@code Sec-WebSocket-Key} ✓
     */
    public static function acceptKey(string $key): string
    {
        return base64_encode(sha1($key . self::GUID, true));
    }

    /**
     * 服务端升级响应报文 ✓。
     *
     * @param string $key 客户端给的 key ✓
     */
    public static function serverResponse(string $key): string
    {
        return "HTTP/1.1 101 Switching Protocols\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Accept: " . self::acceptKey($key) . "\r\n\r\n";
    }

    /**
     * 客户端握手报文 ✓。
     *
     * @param string $path 请求路径 ✓
     * @param string $host 主机（带端口 ✓）
     * @param array<string, string> $headers 额外请求头 ✓
     */
    public static function clientRequest(string $path, string $host, array $headers = []): string
    {
        $key = base64_encode(random_bytes(16));
        $request = "GET " . $path . " HTTP/1.1\r\n"
            . "Host: " . $host . "\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: " . $key . "\r\n"
            . "Sec-WebSocket-Version: " . self::VERSION . "\r\n";
        foreach ($headers as $name => $value) {
            $request .= $name . ': ' . $value . "\r\n";
        }
        return $request . "\r\n";
    }
}
