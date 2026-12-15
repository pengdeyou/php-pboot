<?php

declare(strict_types=1);

namespace Pboot;

/**
 * JSON 编解码。
 *
 * <p>单独抽出来是为了让编解码策略可替换（如换成 faster-json 或自研实现），
 * 同时保持框架核心零第三方依赖。</p>
 */
final class Json
{
    /** 编码为 JSON 字符串。 */
    public static function encode(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_string($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '""';
        }
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if ($encoded === false) {
            throw new \JsonException('JSON 编码失败：' . json_last_error_msg());
        }
        return $encoded;
    }

    /** 解码 JSON 字符串。 */
    public static function decode(string $json, bool $assoc = true): mixed
    {
        $decoded = json_decode($json, $assoc, 512, JSON_THROW_ON_ERROR);
        return $decoded;
    }
}
