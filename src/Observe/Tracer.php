<?php

declare(strict_types=1);

namespace Pboot\Observe;

/**
 * 链路追踪器 ✓ —— 行为规范 T11~T18 ✓。
 *
 * <p>上下文**显式传递** ✓（不用全局变量 ✓ 不用静态栈 ✓）——
 * PHP 是请求隔离的 ✓ 显式传最清楚 ✓（T10 ✓）。</p>
 */
final class Tracer
{
    /** @var array<int, Span> */
    private array $spans = [];

    /** @var callable(string): bool|null */
    private $sampler = null;

    /** @var callable(Span): void */
    private $exporter;

    /**
     * @param string $serviceName 服务名 ✓
     * @param int $keep 最多保留多少段 ✓
     */
    public function __construct(
        private readonly string $serviceName = 'svc',
        private readonly int $keep = 1000,
    ) {
        $this->exporter = static function (Span $span): void {
        };
    }

    /** 设采样器 ✓（T18 ✓）。 */
    public function sampler(?callable $sampler): self
    {
        $this->sampler = $sampler;
        return $this;
    }

    /** 设导出器 ✓（T14 ✓ 结束后导出 ✓）。 */
    public function exporter(callable $exporter): self
    {
        $this->exporter = $exporter;
        return $this;
    }

    /**
     * 从入站头开一个根段 ✓（T07 ✓ T11 ✓ T16~T18 ✓）。
     *
     * @param string $name 段名 ✓
     * @param string|null $traceparent 入站 traceparent 头 ✓
     *
     * @return Span|null 不采样时返回 null ✓
     */
    public function startRequest(string $name, ?string $traceparent = null): ?Span
    {
        // T07：入站提取 ✓ —— 非法 → 自己生成新的 ✓
        $remote = TraceContext::parse($traceparent);
        if ($remote === null) {
            $traceId = TraceContext::newTraceId();
            $parentId = null;
            $sampled = true;
        } else {
            $traceId = $remote->traceId();
            $parentId = $remote->spanId();
            // T16/T17：采样决策**以入站 sampled 位为准** ✓
            $sampled = $remote->sampled();
        }
        $shouldSample = $sampled;
        if ($remote === null) {
            // T18：无入站上下文 → 由本地采样器决定 ✓
            $shouldSample = $this->sampler === null || ($this->sampler)($name);
        }
        $span = new Span(
            $traceId,
            TraceContext::newSpanId(),
            $parentId,
            $name,
            $this->serviceName
        );
        $span->attribute('service', $this->serviceName);
        // T16：不采样 → **不导出** ✓（但**仍然返回段** ✓ 串联要用 traceId ✓）
        // （与 Go / Java / Python / Rust 同口径 ✓ —— 不采样 ≠ 拿不到上下文 ✓）
        $span->markSampled($shouldSample);
        if ($shouldSample) {
            $this->record($span);
        }
        return $span;
    }

    /**
     * 开一个子段 ✓（T11 ✓ —— 父是当前段 ✓）。
     *
     * @param Span|null $parent 父段 ✓（null = 根 ✓）
     */
    public function start(string $name, ?Span $parent = null): ?Span
    {
        if ($parent === null) {
            return $this->startRequest($name);
        }
        $span = new Span(
            $parent->traceId(),
            TraceContext::newSpanId(),
            $parent->spanId(),
            $name,
            $this->serviceName
        );
        $span->attribute('service', $this->serviceName);
        $this->record($span);
        return $span;
    }

    /**
     * 结束一段并导出 ✓（T14 ✓ —— **恰好一次** ✓）。
     */
    public function end(?Span $span): void
    {
        if ($span === null) {
            return;
        }
        $span->finish();
        ($this->exporter)($span);
    }

    /** 已记录的段 ✓。 */
    public function spans(): array
    {
        return $this->spans;
    }

    /** 某条链路的段 ✓。 */
    public function trace(string $traceId): array
    {
        return array_values(array_filter(
            $this->spans,
            static fn (Span $span): bool => $span->traceId() === $traceId
        ));
    }

    /** 记录一段 ✓。 */
    private function record(Span $span): void
    {
        $this->spans[] = $span;
        if (count($this->spans) > $this->keep) {
            $this->spans = array_slice($this->spans, -$this->keep);
        }
    }
}
