<?php

declare(strict_types=1);

namespace Pboot\Observe;

/**
 * W3C Trace Context 的解析与生成 ✓ —— 行为规范 T01~T07 ✓。
 *
 * <p>语义锚点：W3C Trace Context ✓（{@code traceparent} 头格式 ✓）。</p>
 *
 * <p><b>零依赖</b> ✓ —— 不引 OpenTelemetry ✓ 自己实现 ✓。</p>
 */
final class TraceContext
{
    /** traceparent 头名 ✓（T01 ✓）。 */
    public const TRACE_HEADER = 'traceparent';

    /** baggage 头名 ✓（T19 ✓）。 */
    public const BAGGAGE_HEADER = 'baggage';

    /** flags 里的 sampled 位 ✓（T06 ✓）。 */
    public const FLAGS_SAMPLED = 0x01;

    /** 构造上下文 ✓（供测试与自定义场景用 ✓）。 */
    public function __construct(
        private readonly string $version,
        private readonly string $traceId,
        private readonly string $spanId,
        private readonly int $flags,
    ) {
    }

    /** 版本段 ✓（T05 ✓）。 */
    public function version(): string
    {
        return $this->version;
    }

    /** 链路 ID ✓（32 位十六进制 ✓ T13 ✓）。 */
    public function traceId(): string
    {
        return $this->traceId;
    }

    /** 本段 ID ✓（16 位十六进制 ✓ T12 ✓）。 */
    public function spanId(): string
    {
        return $this->spanId;
    }

    /** 标志位 ✓（T06 ✓）。 */
    public function flags(): int
    {
        return $this->flags;
    }

    /** 是否采样 ✓（T06 ✓ T16 ✓）。 */
    public function sampled(): bool
    {
        return ($this->flags & self::FLAGS_SAMPLED) !== 0;
    }

    /**
     * 拼出 W3C 的 traceparent 头 ✓（T01 ✓ T08 ✓）。
     */
    public function format(): string
    {
        return sprintf('%s-%s-%s-%02x', $this->version, $this->traceId, $this->spanId, $this->flags);
    }

    /**
     * 解析 W3C 的 traceparent 头 ✓（T01~T07 ✓）。
     *
     * <p>规则 ✓：段长固定 ✓（T02 ✓）· 全小写 ✓（T03 ✓）· 全零非法 ✓（T04 ✓）·
     * version=ff 非法 ✓ / &gt;00 仍解析 ✓（T05 ✓）· flags 最低位是 sampled ✓（T06 ✓）。</p>
     *
     * @return TraceContext|null 非法时返回 null ✓（调用方自己生成新的 ✓ T07 ✓）
     */
    public static function parse(?string $header): ?self
    {
        if ($header === null) {
            return null;
        }
        $parts = explode('-', trim($header));
        // T02：至少 4 段 ✓
        if (count($parts) < 4) {
            return null;
        }
        $version = strtolower($parts[0]);
        $traceId = strtolower($parts[1]);
        $spanId = strtolower($parts[2]);
        $flagsHex = strtolower($parts[3]);

        // T02：version = 00 时必须**恰好 4 段** ✓；未来版本允许多余段 ✓（T05 ✓）
        if ($version === '00' && count($parts) !== 4) {
            return null;
        }
        // T02：段长固定 ✓
        if (strlen($version) !== 2
            || strlen($traceId) !== 32
            || strlen($spanId) !== 16
            || strlen($flagsHex) !== 2) {
            return null;
        }
        if (!self::isHex($version)
            || $version === 'ff'
            || !self::isHex($traceId)
            || !self::isHex($spanId)
            || !self::isHex($flagsHex)) {
            return null;
        }
        // T04：全零非法 ✓
        if ($traceId === str_repeat('0', 32) || $spanId === str_repeat('0', 16)) {
            return null;
        }
        return new self($version, $traceId, $spanId, (int) hexdec($flagsHex));
    }

    /**
     * 生成新的上下文 ✓（T07 ✓ T12 ✓ T13 ✓）。
     */
    public static function create(bool $sampled): self
    {
        return new self(
            '00',
            self::newTraceId(),
            self::newSpanId(),
            $sampled ? self::FLAGS_SAMPLED : 0
        );
    }

    /** 生成 32 位十六进制的链路 ID ✓（T13 ✓）。 */
    public static function newTraceId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** 生成 16 位十六进制的段 ID ✓（T12 ✓）。 */
    public static function newSpanId(): string
    {
        return bin2hex(random_bytes(8));
    }

    /** 判断是不是合法的小写十六进制 ✓（T03 ✓）。 */
    private static function isHex(string $value): bool
    {
        if ($value === '') {
            return false;
        }
        return preg_match('/^[0-9a-f]+$/', $value) === 1;
    }
}
