<?php

declare(strict_types=1);

namespace Pboot\Auth;

use Pboot\Exception\HttpException;

/**
 * JWT（HS256）。
 *
 * <p>零依赖实现：{@code hash_hmac} + base64url。
 * 用于签发与校验令牌，配合 {@see \Pboot\Middleware\AuthMiddleware} 做接口鉴权。</p>
 *
 * <pre>{@code
 * $token = Jwt::encode(['sub' => '42', 'role' => 'admin'], $secret, ttl: 3600);
 * $claims = Jwt::decode($token, $secret);
 * }</pre>
 */
final class Jwt
{
    /** 支持的签名算法（只做 HS256，够用且实现最小）。 */
    private const ALGORITHM = 'HS256';

    /**
     * 签发令牌。
     *
     * @param array<string, mixed> $payload 业务声明
     * @param string $secret 密钥
     * @param int $ttl 有效期（秒），0 = 永不过期
     * @param array<string, mixed> $extra 额外声明（会覆盖标准声明）
     */
    public static function encode(array $payload, string $secret, int $ttl = 3600, array $extra = []): string
    {
        $now = time();
        $claims = [
            'iat' => $now,
            // ttl = 0 表示永不过期；负数表示「已过期」（便于测试与显式失效）
            'exp' => $ttl !== 0 ? $now + $ttl : 0,
        ] + $extra + $payload;

        $header = self::base64UrlEncode(self::json(['alg' => self::ALGORITHM, 'typ' => 'JWT']));
        $body = self::base64UrlEncode(self::json($claims));
        $signature = self::sign($header . '.' . $body, $secret);

        return $header . '.' . $body . '.' . $signature;
    }

    /**
     * 校验并解析令牌。
     *
     * @return array<string, mixed> 声明
     * @throws HttpException 令牌无效或已过期（401）
     */
    public static function decode(string $token, string $secret): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new HttpException(401, '令牌格式不正确');
        }

        [$header, $body, $signature] = $parts;

        // 签名比对（用 hash_equals 防时序攻击）
        $expected = self::sign($header . '.' . $body, $secret);
        if (!hash_equals($expected, $signature)) {
            throw new HttpException(401, '令牌签名无效');
        }

        $headerData = self::base64UrlDecode($header);
        if (($headerData['alg'] ?? '') !== self::ALGORITHM) {
            throw new HttpException(401, '不支持的签名算法');
        }

        $claims = self::base64UrlDecode($body);

        $now = time();
        if (isset($claims['nbf']) && (int) $claims['nbf'] > $now) {
            throw new HttpException(401, '令牌尚未生效');
        }
        if (isset($claims['exp']) && (int) $claims['exp'] > 0 && (int) $claims['exp'] < $now) {
            throw new HttpException(401, '令牌已过期');
        }

        return $claims;
    }

    /**
     * 校验令牌是否有效（不抛异常）。
     */
    public static function verify(string $token, string $secret): bool
    {
        try {
            self::decode($token, $secret);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** 签名。 */
    private static function sign(string $data, string $secret): string
    {
        return self::base64UrlEncode(hash_hmac('sha256', $data, $secret, true));
    }

    /** JSON 编码（失败即抛）。 */
    private static function json(array $data): string
    {
        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new \RuntimeException('JWT 负载编码失败：' . json_last_error_msg());
        }
        return $encoded;
    }

    /** base64url 编码（无填充）。 */
    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /** base64url 解码。 */
    private static function base64UrlDecode(string $data): array
    {
        $padded = str_pad(strtr($data, '-_', '+/'), (int) (ceil(strlen($data) / 4) * 4), '=', STR_PAD_RIGHT);
        $decoded = base64_decode($padded, true);
        if ($decoded === false) {
            throw new HttpException(401, '令牌内容无法解码');
        }
        $result = json_decode($decoded, true);
        if (!is_array($result)) {
            throw new HttpException(401, '令牌内容格式不正确');
        }
        return $result;
    }
}
