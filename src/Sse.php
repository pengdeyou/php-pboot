<?php

declare(strict_types=1);

namespace Pboot;

/**
 * SSE（Server-Sent Events）事件编码（行为规范 W18 ✓）。
 *
 * <p>帧格式 ✓（与家族其它实现一致 ✓）：</p>
 *
 * <pre>
 * id: 1
 * event: tick
 * data: {"n":1}
 *
 * </pre>
 *
 * <ul>
 *   <li>{@code id:} / {@code event:} / {@code data:} 各占一行 ✓；</li>
 *   <li>帧之间用**空行**分隔 ✓；</li>
 *   <li>多行数据**每行都加** {@code data:} 前缀 ✓；</li>
 *   <li>{@code retry:} 可选（重连间隔毫秒 ✓）。</li>
 * </ul>
 */
final class Sse
{
    /**
     * 编码一个事件帧。
     *
     * @param string $data 事件数据（可多行 ✓）
     * @param string|null $id 事件 ID ✓
     * @param string|null $event 事件名 ✓
     * @param int|null $retry 重连间隔（毫秒 ✓）
     * @return string 帧文本（**末尾带空行** ✓ —— 帧间分隔 ✓）
     */
    public static function event(
        string $data,
        ?string $id = null,
        ?string $event = null,
        ?int $retry = null,
    ): string {
        $out = '';
        if ($id !== null && $id !== '') {
            $out .= 'id: ' . $id . "\n";
        }
        if ($event !== null && $event !== '') {
            $out .= 'event: ' . $event . "\n";
        }
        if ($retry !== null) {
            $out .= 'retry: ' . $retry . "\n";
        }
        // 多行数据每行都加前缀 ✓
        foreach (explode("\n", $data) as $line) {
            $out .= 'data: ' . $line . "\n";
        }
        return $out . "\n";
    }

    /**
     * 编码一条注释行（心跳用 ✓ —— 注释行不会触发客户端事件 ✓）。
     *
     * @param string $text 注释内容 ✓
     * @return string 帧文本 ✓
     */
    public static function comment(string $text = ''): string
    {
        return ': ' . $text . "\n\n";
    }
}
