<?php

declare(strict_types=1);

namespace Hboot\Exception;

/**
 * 校验异常。
 *
 * <p>对应 FastAPI 的 422 响应体：{@code {"detail": [{"loc": ..., "msg": ..., "type": ...}]}}。</p>
 */
final class ValidationException extends \RuntimeException
{
    /** 请求体之外的来源（查询参数 / 路径参数）。 */
    private const OTHER_SOURCES = ['body', 'query', 'path', 'header', 'cookie'];

    /**
     * @param array<int|string, mixed> $errors Pydantic 风格错误列表，或旧的「字段名 => 错误信息」映射
     */
    public function __construct(
        public readonly array $errors = [],
    ) {
        parent::__construct('Request validation failed');
    }

    /**
     * 归一化错误项，统一成 Pydantic 结构。
     *
     * @param array<int|string, mixed> $errors
     * @return array<int, array{loc: array<int, string>, msg: string, type: string}>
     */
    private static function normalize(array $errors): array
    {
        $normalized = [];

        foreach ($errors as $key => $value) {
            if (is_array($value) && array_key_exists('msg', $value)) {
                $loc = (array) ($value['loc'] ?? []);
                $normalized[] = [
                    'loc' => self::withSource($loc, $key),
                    'msg' => (string) $value['msg'],
                    'type' => (string) ($value['type'] ?? 'value_error'),
                ];
                continue;
            }

            $normalized[] = [
                'loc' => ['body', (string) $key],
                'msg' => (string) $value,
                'type' => 'value_error',
            ];
        }

        return $normalized;
    }

    /**
     * 补上来源前缀（body / query / path）。
     *
     * @param array<int, string> $loc
     * @return array<int, string>
     */
    private static function withSource(array $loc, int|string $key): array
    {
        if ($loc === []) {
            return ['body', (string) $key];
        }
        if (!in_array($loc[0], self::OTHER_SOURCES, true)) {
            array_unshift($loc, 'body');
        }
        return array_values($loc);
    }

    /** FastAPI 风格的错误明细。 */
    public function detail(): array
    {
        return ['detail' => self::normalize($this->errors)];
    }
}
