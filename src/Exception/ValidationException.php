<?php

declare(strict_types=1);

namespace Hboot\Exception;

/**
 * 校验异常。
 *
 * <p>对应 FastAPI 的 422 响应体：{@code {"detail": [{"loc": ..., "msg": ...}]}}。</p>
 */
final class ValidationException extends \RuntimeException
{
    /**
     * @param array<string, string> $errors 字段名 => 错误信息
     */
    public function __construct(
        public readonly array $errors,
    ) {
        parent::__construct('Request validation failed');
    }

    /** FastAPI 风格的错误明细。 */
    public function detail(): array
    {
        $detail = [];
        foreach ($this->errors as $field => $message) {
            $detail[] = ['loc' => ['body', $field], 'msg' => $message, 'type' => 'value_error'];
        }
        return ['detail' => $detail];
    }
}
