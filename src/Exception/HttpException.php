<?php

declare(strict_types=1);

namespace Hboot\Exception;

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
