<?php

declare(strict_types=1);

namespace Pboot\Observe;

/**
 * 链路追踪的一段 ✓ —— 行为规范 T11~T15 ✓ T20 ✓。
 *
 * <p>生命周期 ✓：创建 → 写属性 → **结束** → 导出 ✓
 * 结束后**不可再写属性** ✓（T14 ✓）。</p>
 */
final class Span
{
    public const STATUS_UNSET = 'unset';
    public const STATUS_OK = 'ok';
    public const STATUS_ERROR = 'error';

    /** @var array<string, string> */
    private array $attributes = [];

    /** @var array<int, array{name: string, at: float}> */
    private array $events = [];

    private string $status = self::STATUS_UNSET;

    private ?float $endNano = null;

    /** 本次是否**采样** ✓（T16 ✓ —— 不采样的段**不导出** ✓ 但上下文仍在 ✓）。 */
    private bool $sampled = true;

    /**
     * @param string $traceId 链路 ID ✓（T13 ✓）
     * @param string $spanId 本段 ID ✓（T12 ✓）
     * @param string|null $parentId 父段 ID ✓（null = 根 ✓）
     * @param string $name 段名 ✓
     * @param string $service 服务名 ✓
     */
    /**
     * 本次是否**采样** ✓（T16 ✓）。
     */
    public function sampled(): bool
    {
        return $this->sampled;
    }

    /**
     * 标记本次是否**采样** ✓（T16 ✓ —— 不采样 → 不导出 ✓）。
     */
    public function markSampled(bool $value): self
    {
        $this->sampled = $value;
        return $this;
    }

    public function __construct(
        private readonly string $traceId,
        private readonly string $spanId,
        private readonly ?string $parentId,
        private readonly string $name,
        private readonly string $service = '',
    ) {
    }

    /** 链路 ID ✓。 */
    public function traceId(): string
    {
        return $this->traceId;
    }

    /** 本段 ID ✓。 */
    public function spanId(): string
    {
        return $this->spanId;
    }

    /** 父段 ID ✓（null = 根 ✓）。 */
    public function parentId(): ?string
    {
        return $this->parentId;
    }

    /** 段名 ✓。 */
    public function name(): string
    {
        return $this->name;
    }

    /** 服务名 ✓。 */
    public function service(): string
    {
        return $this->service;
    }

    /** 是否已结束 ✓（T14 ✓）。 */
    public function finished(): bool
    {
        return $this->endNano !== null;
    }

    /**
     * 设置属性 ✓（T20 ✓）。
     *
     * <p>重复设置**覆盖**旧值 ✓ · 空键忽略 ✓ · **已结束的段不能再写** ✓（T14 ✓）。</p>
     */
    public function attribute(string $key, string $value): self
    {
        if ($key === '' || $this->finished()) {
            return $this;
        }
        $this->attributes[$key] = $value;
        return $this;
    }

    /** 属性表 ✓（T20 ✓）。 */
    public function attributes(): array
    {
        return $this->attributes;
    }

    /** 记一个事件 ✓。 */
    public function event(string $name): self
    {
        if ($this->finished()) {
            return $this;
        }
        $this->events[] = ['name' => $name, 'at' => microtime(true)];
        return $this;
    }

    /** 事件列表 ✓。 */
    public function events(): array
    {
        return $this->events;
    }

    /** 状态 ✓（T15 ✓）。 */
    public function status(): string
    {
        return $this->status;
    }

    /** 设状态 ✓（T15 ✓）。 */
    public function status_(string $status): self
    {
        if (!$this->finished()) {
            $this->status = $status;
        }
        return $this;
    }

    /** 标记为错误 ✓（T15 ✓）。 */
    public function markError(string $key, string $message): self
    {
        $this->status = self::STATUS_ERROR;
        return $this->attribute($key, $message);
    }

    /**
     * 结束这段 ✓（T14 ✓ —— **恰好一次** ✓）。
     *
     * <p>重复结束是**无操作** ✓（不能把结束时间改两次 ✓）。</p>
     */
    public function finish(): self
    {
        if ($this->endNano === null) {
            $this->endNano = microtime(true);
        }
        return $this;
    }
}
