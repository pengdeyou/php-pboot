<?php

declare(strict_types=1);

namespace Pboot\WebSocket;

/**
 * WebSocket 连接状态机（行为规范 W19 ✓）。
 *
 * <p>职责 ✓：</p>
 * <ul>
 *   <li>收帧 ✓（缓冲区里可能有多帧 ✓ 逐帧取 ✓）；</li>
 *   <li>ping **自动回 pong** ✓（不用业务代码操心 ✓）；</li>
 *   <li>关闭帧**正常收尾** ✓（标记已关闭 ✓ 不再产出业务帧 ✓）；</li>
 *   <li>文本帧**原样回显** ✓（用 {@see self::echo()} ✓）。</li>
 * </ul>
 */
final class Connection
{
    /** @var string 收缓冲 */
    private string $buffer = '';

    /** @var string 待发缓冲（pong / 回显 ✓） */
    private string $outgoing = '';

    /** @var bool 是否已关闭 */
    private bool $closed = false;

    /**
     * @param bool $maskOutgoing 发帧是否掩码（客户端为 true ✓ 服务端为 false ✓）
     */
    public function __construct(
        private readonly bool $maskOutgoing = false,
    ) {
    }

    /**
     * 喂入收到的字节 ✓。
     */
    public function feed(string $bytes): void
    {
        $this->buffer .= $bytes;
    }

    /**
     * 取下一帧 ✓（ping 自动回 pong ✓ 关闭帧标记收尾 ✓）。
     *
     * @return array{opcode:int, payload:string}|null
     *         没有完整帧时返回 null ✓
     */
    public function nextFrame(): ?array
    {
        while (true) {
            if ($this->closed) {
                return null;
            }
            $frame = Frame::decode($this->buffer);
            if ($frame === null) {
                return null;
            }
            $this->buffer = substr($this->buffer, $frame['consumed']);

            if ($frame['opcode'] === Frame::OP_PING) {
                // ping → 自动回 pong ✓（行为规范 W19 ✓）
                $this->outgoing .= Frame::encode(Frame::OP_PONG, $frame['payload'], $this->maskOutgoing);
                continue;
            }
            if ($frame['opcode'] === Frame::OP_CLOSE) {
                $this->closed = true;
                return ['opcode' => Frame::OP_CLOSE, 'payload' => $frame['payload']];
            }
            return ['opcode' => $frame['opcode'], 'payload' => $frame['payload']];
        }
    }

    /**
     * 文本回显 ✓（行为规范 W19 ✓ —— 文本帧能原样回显 ✓）。
     */
    public function echo(string $payload): void
    {
        $this->outgoing .= Frame::encode(Frame::OP_TEXT, $payload, $this->maskOutgoing);
    }

    /**
     * 主动关闭 ✓（发关闭帧 ✓）。
     */
    public function close(int $code = 1000, string $reason = ''): void
    {
        if ($this->closed) {
            return;
        }
        $payload = pack('n', $code) . $reason;
        $this->outgoing .= Frame::encode(Frame::OP_CLOSE, $payload, $this->maskOutgoing);
        $this->closed = true;
    }

    /**
     * 取出待发字节 ✓（pong / 回显 / 关闭帧 ✓）。
     */
    public function takeOutgoing(): string
    {
        $out = $this->outgoing;
        $this->outgoing = '';
        return $out;
    }

    /** 是否已关闭 ✓。 */
    public function isClosed(): bool
    {
        return $this->closed;
    }
}
