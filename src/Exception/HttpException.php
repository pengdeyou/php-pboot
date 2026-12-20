<?php

declare(strict_types=1);

namespace Pboot\Exception;

/**
 * HTTP 异常。
 *
 * <p>对应 FastAPI 的 {@code HTTPException}：抛出后由应用层转成对应状态码的 JSON 响应。</p>
 */
class HttpException extends \RuntimeException
{
    /**
     * @param string $detail 错误详情文案
     * @param array<string, mixed> $detail_data 附加的错误详情
     */
    /**
     * 从 4 位错误码里取出 HTTP 状态（行为规范 W07 ✓）。
     *
     * <p>约定：**前 3 位是 HTTP 状态，后 1 位是子码** ✓ ——
     * 4002 → 400 ✓；5001 → 500 ✓；200 → 200 ✓。
     * 网关按状态重试 / 熔断 ✓，业务按子码分支 ✓，一张表不用维护两套码 ✓。</p>
     */
    public static function statusFromCode(int $code): int
    {
        if ($code >= 100 && $code <= 599) {
            return $code;
        }
        if ($code >= 1000 && $code <= 9999) {
            return intdiv($code, 10);
        }
        return 500;
    }

    public function __construct(
        public readonly int $statusCode,
        string $detail = '',
        public readonly array $detail_data = [],
    ) {
        parent::__construct($detail !== '' ? $detail : self::DEFAULT_MESSAGES[$statusCode] ?? 'HTTP Error');
    }

    /** 错误详情（与 FastAPI 的 detail 字段对齐）。 */
    public function detail(): array
    {
        return ['detail' => $this->getMessage(), ...$this->detail_data];
    }

    public const DEFAULT_MESSAGES = [
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        404 => 'Not Found',
        405 => 'Method Not Allowed',
        422 => 'Unprocessable Entity',
        500 => 'Internal Server Error',
    ];
}
