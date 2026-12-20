<?php

declare(strict_types=1);

namespace Pboot\WebSocket;

/**
 * WebSocket 帧（RFC 6455 ✓ —— 行为规范 W19 ✓）。
 *
 * <p>只做**协议层** ✓：帧编解码 ✓ 掩码 ✓ 不依赖具体 SAPI ✓
 * （Swoole / Workerman 直接用它读写连接 ✓）。</p>
 */
final class Frame
{
    public const OP_CONTINUATION = 0x0;
    public const OP_TEXT = 0x1;
    public const OP_BINARY = 0x2;
    public const OP_CLOSE = 0x8;
    public const OP_PING = 0x9;
    public const OP_PONG = 0xA;

    /** 客户端发往服务端的帧**必须掩码** ✓。 */
    public const REQUIRED_MASK = true;

    /**
     * 编码一帧 ✓。
     *
     * @param int $opcode 帧类型 ✓
     * @param string $payload 载荷 ✓
     * @param bool $mask 是否掩码（客户端发帧为 true ✓ 服务端回帧为 false ✓）
     */
    public static function encode(int $opcode, string $payload = '', bool $mask = true): string
    {
        $frame = chr(0x80 | $opcode); // FIN=1 ✓

        $length = strlen($payload);
        $maskBit = $mask ? 0x80 : 0x00;
        if ($length < 126) {
            $frame .= chr($maskBit | $length);
        } elseif ($length <= 0xFFFF) {
            $frame .= chr($maskBit | 126) . pack('n', $length);
        } else {
            $frame .= chr($maskBit | 127) . pack('J', $length);
        }

        if (!$mask) {
            return $frame . $payload;
        }

        $key = random_bytes(4);
        $masked = '';
        for ($i = 0, $len = strlen($payload); $i < $len; $i++) {
            $masked .= $payload[$i] ^ $key[$i % 4];
        }
        return $frame . $key . $masked;
    }

    /**
     * 解码一帧 ✓（缓冲区里可能有多帧 ✓ 只取第一帧 ✓）。
     *
     * @param string $buffer 缓冲区 ✓
     * @return array{opcode:int, payload:string, fin:bool, consumed:int}|null
     *         解不出完整一帧时返回 null ✓
     */
    public static function decode(string $buffer): ?array
    {
        $length = strlen($buffer);
        if ($length < 2) {
            return null;
        }

        $first = ord($buffer[0]);
        $second = ord($buffer[1]);
        $fin = ($first & 0x80) !== 0;
        $opcode = $first & 0x0F;
        $masked = ($second & 0x80) !== 0;
        $payloadLength = $second & 0x7F;
        $offset = 2;

        if ($payloadLength === 126) {
            if ($length < 4) {
                return null;
            }
            $payloadLength = unpack('n', substr($buffer, 2, 2))[1];
            $offset = 4;
        } elseif ($payloadLength === 127) {
            if ($length < 10) {
                return null;
            }
            $payloadLength = unpack('J', substr($buffer, 2, 8))[1];
            $offset = 10;
        }

        $key = '';
        if ($masked) {
            if ($length < $offset + 4) {
                return null;
            }
            $key = substr($buffer, $offset, 4);
            $offset += 4;
        }

        if ($length < $offset + $payloadLength) {
            return null; // 帧还没收全 ✓
        }

        $payload = substr($buffer, $offset, $payloadLength);
        if ($masked) {
            $unmasked = '';
            for ($i = 0, $len = strlen($payload); $i < $len; $i++) {
                $unmasked .= $payload[$i] ^ $key[$i % 4];
            }
            $payload = $unmasked;
        }

        return [
            'opcode' => $opcode,
            'payload' => $payload,
            'fin' => $fin,
            'consumed' => $offset + $payloadLength,
        ];
    }

    /** 是不是控制帧（控制帧不能分片 ✓ 且载荷 ≤125 字节 ✓）。 */
    public static function isControl(int $opcode): bool
    {
        return $opcode >= 0x8;
    }
}
