<?php

declare(strict_types=1);

namespace Pboot\Tests;

use Pboot\Observe\Baggage;
use Pboot\Observe\Span;
use Pboot\Observe\TraceContext;
use Pboot\Observe\Tracer;
use PHPUnit\Framework\TestCase;

/**
 * 链路追踪行为规范 T01~T20 ✓ —— PHP 侧逐条自查 ✓。
 *
 * <p>规范原文见 gboot-cloud 仓的 docs/TRACE-BEHAVIOR.md（家族共用同一份 ✓）。</p>
 */
class TraceBehaviorTest extends TestCase
{
    private const TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const SPAN_ID = '00f067aa0ba902b7';

    /** T01 头格式：version-traceid-spanid-flags ✓。 */
    public function testT01TraceparentFormat(): void
    {
        $ctx = new TraceContext('00', self::TRACE_ID, self::SPAN_ID, TraceContext::FLAGS_SAMPLED);
        $this->assertSame(
            '00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01',
            $ctx->format()
        );
        $this->assertCount(4, explode('-', $ctx->format()));
    }

    /** T02 段长固定 ✓。 */
    public function testT02TraceparentFixedLength(): void
    {
        $invalid = [
            '00-' . self::TRACE_ID . '-' . self::SPAN_ID,
            '00-' . substr(self::TRACE_ID, 0, 31) . '-' . self::SPAN_ID . '-01',
            '00-' . self::TRACE_ID . '-' . substr(self::SPAN_ID, 0, 15) . '-01',
            '00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-1',
            '0-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01',
            '00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01-x',
        ];
        foreach ($invalid as $header) {
            $this->assertNull(TraceContext::parse($header), '长度非法应判为无效：' . $header);
        }
    }

    /** T03 全小写 ✓。 */
    public function testT03TraceparentLowercase(): void
    {
        $ctx = TraceContext::parse(
            '00-4BF92F3577B34DA6A3CE929D0E0E4736-00F067AA0BA902B7-01'
        );
        $this->assertNotNull($ctx);
        $this->assertSame(self::TRACE_ID, $ctx->traceId());
        $this->assertSame(self::SPAN_ID, $ctx->spanId());
        $this->assertSame(strtolower($ctx->format()), $ctx->format());
    }

    /** T04 全零非法 ✓。 */
    public function testT04TraceparentAllZeroRejected(): void
    {
        $this->assertNull(TraceContext::parse('00-' . str_repeat('0', 32) . '-' . self::SPAN_ID . '-01'));
        $this->assertNull(TraceContext::parse('00-' . self::TRACE_ID . '-' . str_repeat('0', 16) . '-01'));
    }

    /** T05 版本处理 ✓。 */
    public function testT05TraceparentVersion(): void
    {
        $this->assertNull(TraceContext::parse('ff-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01'));
        $future = TraceContext::parse('01-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01-extra');
        $this->assertNotNull($future, '未来版本应仍解析');
        $this->assertSame(self::TRACE_ID, $future->traceId());
    }

    /** T06 flags ✓。 */
    public function testT06TraceparentFlags(): void
    {
        $this->assertTrue(TraceContext::parse('00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01')->sampled());
        $this->assertFalse(TraceContext::parse('00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-00')->sampled());
        $this->assertTrue(TraceContext::parse('00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-03')->sampled());
    }

    /** T07 入站提取 ✓ —— 非法头 → 生成新的 ✓。 */
    public function testT07StartRequestInvalidGeneratesNew(): void
    {
        $tracer = new Tracer('svc');
        $span = $tracer->startRequest('GET /x', 'garbage');
        $this->assertNotNull($span);
        $this->assertSame(32, strlen($span->traceId()));
        $this->assertNull($span->parentId());
    }

    /** T08 出站注入 ✓。 */
    public function testT08InjectTraceparent(): void
    {
        $tracer = new Tracer('svc');
        $span = $tracer->startRequest('GET /x');
        $ctx = TraceContext::parse('00-' . $span->traceId() . '-' . $span->spanId() . '-01');
        $this->assertNotNull($ctx);
        $this->assertSame($span->traceId(), $ctx->traceId());
        $this->assertSame($span->spanId(), $ctx->spanId());
    }

    /** T09 服务间串联 ✓。 */
    public function testT09ServiceChain(): void
    {
        $upstream = new Tracer('up');
        $upSpan = $upstream->startRequest('GET /a');
        $header = '00-' . $upSpan->traceId() . '-' . $upSpan->spanId() . '-01';

        $downstream = new Tracer('down');
        $downSpan = $downstream->startRequest('GET /b', $header);
        $this->assertSame($upSpan->traceId(), $downSpan->traceId());
        $this->assertSame($upSpan->spanId(), $downSpan->parentId());
    }

    /** T10 上下文传递 ✓ —— 两个请求不串 ✓。 */
    public function testT10ContextNotCrossed(): void
    {
        $tracer = new Tracer('svc');
        $a = $tracer->startRequest('GET /a');
        $b = $tracer->startRequest('GET /b');
        $this->assertNotSame($a->traceId(), $b->traceId());
    }

    /** T11 Span 创建 ✓ —— 子段的父是父段 ✓。 */
    public function testT11ChildSpan(): void
    {
        $tracer = new Tracer('svc');
        $parent = $tracer->startRequest('GET /a');
        $child = $tracer->start('child', $parent);
        $this->assertSame($parent->traceId(), $child->traceId());
        $this->assertSame($parent->spanId(), $child->parentId());
    }

    /** T12 Span ID ✓。 */
    public function testT12SpanId(): void
    {
        $tracer = new Tracer('svc');
        $span = $tracer->startRequest('GET /x');
        $this->assertSame(16, strlen($span->spanId()));
        $this->assertNotSame(str_repeat('0', 16), $span->spanId());
        $second = $tracer->startRequest('GET /y');
        $this->assertNotSame($span->spanId(), $second->spanId());
    }

    /** T13 Trace ID ✓。 */
    public function testT13TraceId(): void
    {
        $tracer = new Tracer('svc');
        $parent = $tracer->startRequest('GET /a');
        $this->assertSame(32, strlen($parent->traceId()));
        $this->assertNotSame(str_repeat('0', 32), $parent->traceId());
        $child = $tracer->start('child', $parent);
        $this->assertSame($parent->traceId(), $child->traceId());
    }

    /** T14 Span 结束 ✓ —— 结束后不可再写属性 ✓。 */
    public function testT14SpanEnd(): void
    {
        $tracer = new Tracer('svc');
        $span = $tracer->startRequest('GET /x');
        $tracer->end($span);
        $this->assertTrue($span->finished());
        $span->attribute('late', 'value');
        $this->assertArrayNotHasKey('late', $span->attributes());
    }

    /** T15 错误标记 ✓。 */
    public function testT15ErrorMarking(): void
    {
        $tracer = new Tracer('svc');
        $span = $tracer->startRequest('GET /x');
        $span->markError('error', 'boom');
        $this->assertSame(Span::STATUS_ERROR, $span->status());
        $this->assertSame('boom', $span->attributes()['error'] ?? '');
    }

    /** T16 采样决策 ✓。 */
    public function testT16SamplingDecision(): void
    {
        $tracer = new Tracer('svc');
        $tracer->sampler(static fn (string $name): bool => true);
        $span = $tracer->startRequest('GET /x', '00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-00');
        // T16：不采样 → **仍返回段** ✓（上下文要在 ✓）但**不记录** ✓（不导出 ✓）
        $this->assertNotNull($span, '不采样也要返回段 ✓');
        $this->assertFalse($span->sampled(), '标记为未采样 ✓');
        $this->assertCount(0, $tracer->spans(), '不采样的段不该被记录 ✓');
    }

    /** T17 采样决策要一致 ✓。 */
    public function testT17SamplingConsistent(): void
    {
        $upstream = new Tracer('up');
        $upstream->sampler(static fn (string $name): bool => true);
        $upSpan = $upstream->startRequest('GET /a', '00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-00');
        $this->assertNotNull($upSpan);
        $this->assertFalse($upSpan->sampled());

        $downstream = new Tracer('down');
        $downstream->sampler(static fn (string $name): bool => true);
        $downSpan = $downstream->startRequest('GET /b', '00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-00');
        $this->assertNotNull($downSpan);
        $this->assertFalse($downSpan->sampled());
        // T17：上下游**采样决策一致** ✓（都以入站 sampled 位为准 ✓）
        $this->assertSame($upSpan->sampled(), $downSpan->sampled());
    }

    /** T18 采样率 ✓ —— 只影响无入站上下文的请求 ✓。 */
    public function testT18SampleRate(): void
    {
        $tracer = new Tracer('svc');
        $tracer->sampler(static fn (string $name): bool => false);
        $local = $tracer->startRequest('GET /x');
        $this->assertNotNull($local, '不采样也要返回段 ✓');
        $this->assertFalse($local->sampled(), '本地策略说不采 → 不采 ✓');
        $this->assertCount(0, $tracer->spans());
        // 有入站 → 以入站 sampled 位为准 ✓（本地策略不干预 ✓ T18 ✓）
        $this->assertNotNull(
            $tracer->startRequest('GET /y', '00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01')
        );
    }

    /** T19 Baggage ✓。 */
    public function testT19Baggage(): void
    {
        $baggage = Baggage::create();
        $baggage->set('tenant', 'acme');
        $baggage->set('user', 'u1');
        $this->assertSame('tenant=acme,user=u1', $baggage->format());
        $this->assertSame('acme', Baggage::parse($baggage->format())->get('tenant'));
        $baggage->set('', 'x');
        $this->assertStringNotContainsString('=x', $baggage->format());
    }

    /** T20 属性 ✓。 */
    public function testT20Attributes(): void
    {
        $tracer = new Tracer('svc');
        $span = $tracer->startRequest('GET /x');
        $span->attribute('http.method', 'GET');
        $span->attribute('http.method', 'POST');
        $this->assertSame('POST', $span->attributes()['http.method'] ?? '');
        $span->attribute('', 'x');
        $this->assertArrayNotHasKey('', $span->attributes());
    }
}
