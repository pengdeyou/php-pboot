<?php

declare(strict_types=1);

namespace Pboot\Distributed;

/**
 * 二进制值 ✓ —— 让 PHP 能**显式**区分「二进制」与「普通字符串」✓。
 *
 * <p>为什么需要它 ✓ —— PHP 的 string 不区分二进制与文本 ✓
 * 如果靠「值长得像不像 base64」去猜 ✓ 就会误判业务字符串 ✗
 * （Z10 ✓ —— 只有明确的标记才还原 ✓）。</p>
 *
 * <p>用法 ✓：</p>
 * <pre>
 * $value = new BytesValue("\x00\x01\xff");
 * $json = json_encode(Bytes::wrap($value));   // {"$bytes":"AAH/"}
 * $back = Bytes::unwrap(json_decode($json, true));   // 原始二进制串 ✓
 * </pre>
 */
final class BytesValue
{
    /**
     * @param string $bytes 原始字节 ✓
     */
    public function __construct(public readonly string $bytes)
    {
    }

    /**
     * 字节长度 ✓。
     *
     * @return int 长度 ✓
     */
    public function length(): int
    {
        return strlen($this->bytes);
    }
}
