<?php

declare(strict_types=1);

namespace Pboot\Distributed;

use InvalidArgumentException;

/**
 * 原始字节支持 —— 行为规范 Z01~Z20 ✓。
 *
 * <p>JSON 载体无法安全承载任意二进制 ✓ —— Bytes 用带标记的包装
 * （{@code {"$bytes":"<base64>"}}）在 JSON 中无损传递二进制串 ✓ ——
 * 供 HTTP / WebSocket / gRPC-json 统一使用 ✓。</p>
 *
 * <p>纯二进制场景直接走裸字节 ✓ —— 不经 JSON ✓（Z14 ✓）。</p>
 *
 * <p>零依赖 ✓ —— 只用 PHP 内置函数 ✓。</p>
 */
final class Bytes
{
    /** JSON 字节标记键 ✓（Z01 ✓ —— 跨语言必须一致 ✓）。 */
    public const MARK = '$bytes';

    private function __construct()
    {
    }

    /**
     * 字节 → Base64 文本 ✓（标准 Base64 ✓ 含填充 ✓ —— Z02 ✓）。
     *
     * @param string $data 字节 ✓
     *
     * @return string Base64 文本 ✓
     */
    public static function toBase64(string $data): string
    {
        return base64_encode($data);
    }

    /**
     * Base64 文本 → 字节 ✓（容忍换行 / 空白 ✓ —— 非法输入报错 ✓ Z03 / Z11 ✓）。
     *
     * @param string $text Base64 文本 ✓
     *
     * @throws InvalidArgumentException 解码失败时抛出 ✓
     *
     * @return string 字节 ✓
     */
    public static function fromBase64(string $text): string
    {
        $cleaned = (string) preg_replace('/\s+/', '', $text);
        $decoded = base64_decode($cleaned, true);
        if ($decoded === false) {
            throw new InvalidArgumentException('Base64 解码失败');
        }
        return $decoded;
    }

    /**
     * 字节 → 小写十六进制 ✓（Z04 ✓ —— 小写 ✓ —— Z19 ✓）。
     *
     * @param string $data 字节 ✓
     *
     * @return string 十六进制文本 ✓
     */
    public static function toHex(string $data): string
    {
        return bin2hex($data);
    }

    /**
     * 十六进制 → 字节 ✓（奇数长度或非法字符报错 ✓ —— Z04 / Z12 ✓）。
     *
     * @param string $hex 十六进制文本 ✓
     *
     * @throws InvalidArgumentException 格式不对时抛出 ✓
     *
     * @return string 字节 ✓
     */
    public static function fromHex(string $hex): string
    {
        if (strlen($hex) % 2 !== 0) {
            throw new InvalidArgumentException('十六进制长度必须为偶数');
        }
        $decoded = @hex2bin($hex);
        if ($decoded === false) {
            throw new InvalidArgumentException('十六进制解码失败：含非法字符');
        }
        return $decoded;
    }

    /**
     * 字符串 → UTF-8 字节 ✓（Z05 ✓ —— 不用平台默认编码 ✓）。
     *
     * @param string $text 文本 ✓
     *
     * @return string 字节 ✓
     */
    public static function utf8(string $text): string
    {
        return $text;
    }

    /**
     * 把值包装为 JSON 安全形式 ✓（Z06 ✓ —— 只包一层 ✓ —— 非字节原样 ✓）。
     *
     * @param mixed $value 任意值 ✓
     *
     * @return mixed 字节 → {@code {"$bytes":"<base64>"}} ✓；其余原样 ✓
     */
    public static function wrap(mixed $value): mixed
    {
        // PHP 的二进制串就是 string ✓ —— 用「是不是 JSON 可识别的标量」区分太脆弱 ✗
        // 所以约定 ✓ —— 显式调用 wrapBytes ✓ 才包 ✓
        if ($value instanceof BytesValue) {
            return [self::MARK => self::toBase64($value->bytes)];
        }
        return $value;
    }

    /**
     * 把 JSON 解码后的通用对象还原 ✓（Z07 ✓ —— 不含标记键原样 ✓）。
     *
     * @param mixed $value 任意值 ✓
     *
     * @throws InvalidArgumentException 标记值不是合法 Base64 时抛出 ✓（Z11 ✓）
     *
     * @return mixed 含 $bytes 的对象 → 字节 ✓；其余原样 ✓
     */
    public static function unwrap(mixed $value): mixed
    {
        if (is_array($value) && array_key_exists(self::MARK, $value)) {
            $encoded = $value[self::MARK];
            if (is_string($encoded)) {
                return self::fromBase64($encoded);
            }
        }
        return $value;
    }

    /**
     * 包装对象里的**字节字段** ✓（Z09 ✓ —— 只处理顶层字段 ✓ 不递归 ✓）。
     *
     * @param array<string, mixed> $values 字段表 ✓
     *
     * @return array<string, mixed> 包装后的表 ✓
     */
    public static function wrapMap(array $values): array
    {
        $wrapped = [];
        foreach ($values as $key => $value) {
            $wrapped[$key] = self::wrap($value);
        }
        return $wrapped;
    }

    /**
     * 还原对象里的**字节字段** ✓（Z09 ✓ —— 只处理顶层字段 ✓）。
     *
     * @param array<string, mixed> $values 字段表 ✓
     *
     * @throws InvalidArgumentException 标记值非法时抛出 ✓
     *
     * @return array<string, mixed> 还原后的表 ✓
     */
    public static function unwrapMap(array $values): array
    {
        $unwrapped = [];
        foreach ($values as $key => $value) {
            $unwrapped[$key] = self::unwrap($value);
        }
        return $unwrapped;
    }
}
