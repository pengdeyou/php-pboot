<?php

declare(strict_types=1);

namespace Pboot\Tests;

use Pboot\Observe\Baggage;
use Pboot\Observe\Span;
use Pboot\Observe\Tracer;
use Pboot\Observe\TraceContext;
use PHPUnit\Framework\TestCase;

/**
 * 追踪语料对照 ✓（家族规范 T01~T20 ✓）。
 *
 * <p>与 Go / Java / Python / Rust 共用同一份 {@code trace_corpus.json} ✓ ——
 * 同一 traceparent 在五语言里必须解析出**同样的结果** ✓。</p>
 */
class TraceCorpusTest extends TestCase
{
    /** @return array<string, mixed> */
    private function corpus(): array
    {
        $raw = file_get_contents(__DIR__ . '/fixtures/trace_corpus.json');
        self::assertNotFalse($raw, '语料文件缺失');
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        return $data;
    }

    /** 逐条核对 traceparent 解析 ✓（T01~T07 ✓）。 */
    public function testCorpusParse(): void
    {
        foreach ($this->corpus()['parse_cases'] as $item) {
            $this->assertSame(
                $item['valid'],
                TraceContext::parse($item['header']) !== null,
                $item['id']
            );
            if (!$item['valid']) {
                continue;
            }
            $ctx = TraceContext::parse($item['header']);
            $this->assertSame($item['trace_id'], $ctx->traceId(), $item['id']);
            $this->assertSame($item['span_id'], $ctx->spanId(), $item['id']);
            $this->assertSame($item['sampled'], $ctx->sampled(), $item['id']);
        }
    }

    /** 逐条核对出站注入 ✓（T08 ✓）。 */
    public function testCorpusInject(): void
    {
        foreach ($this->corpus()['inject_cases'] as $item) {
            $flags = $item['sampled'] ? TraceContext::FLAGS_SAMPLED : 0;
            $ctx = new TraceContext('00', $item['trace_id'], $item['span_id'], $flags);
            $this->assertSame($item['expect_header'], $ctx->format(), $item['id']);
        }
    }

    /** 逐条核对服务间串联 ✓（T09 ✓）。 */
    public function testCorpusChain(): void
    {
        foreach ($this->corpus()['chain_cases'] as $item) {
            $upstream = new TraceContext(
                '00',
                $item['upstream_trace_id'],
                $item['upstream_span_id'],
                TraceContext::FLAGS_SAMPLED
            );
            $downstream = TraceContext::parse($upstream->format());
            $this->assertNotNull($downstream, $item['id']);
            $this->assertSame($item['expect_downstream_trace_id'], $downstream->traceId(), $item['id']);
            $this->assertSame($item['expect_downstream_parent_id'], $downstream->spanId(), $item['id']);
        }
    }

    /** 逐条核对 baggage ✓（T19 ✓）。 */
    public function testCorpusBaggage(): void
    {
        foreach ($this->corpus()['baggage_cases'] as $item) {
            $baggage = Baggage::parse($item['header']);
            $this->assertCount(count($item['expect']), $baggage->format() === '' ? [] : $this->pairs($baggage), $item['id']);
            foreach ($item['expect'] as $key => $value) {
                $this->assertSame($value, $baggage->get((string) $key), $item['id'] . ' ' . $key);
            }
        }
    }

    /** 逐条核对上下文隔离 ✓（T10 ✓）。 */
    public function testCorpusIsolation(): void
    {
        $tracer = new \Pboot\Observe\Tracer('svc');
        foreach ($this->corpus()['isolation_cases'] as $item) {
            $a = $tracer->startRequest('GET /a');
            $b = $tracer->startRequest('GET /b');
            $different = $a->traceId() !== $b->traceId();
            $this->assertSame($item['expect_different'], $different, $item['id']);
        }
    }

    /**
     * 把 baggage 拆成键值对 ✓（数项数用 ✓）。
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private function pairs(Baggage $baggage): array
    {
        $out = [];
        foreach (explode(',', $baggage->format()) as $pair) {
            if ($pair === '') {
                continue;
            }
            $out[] = explode('=', $pair, 2);
        }
        return $out;
    }

    /** 逐条核对 span 行为 ✓（T11~T18 ✓）。 */
    public function testCorpusSpan(): void
    {
        foreach ($this->corpus()['span_cases'] as $item) {
            $id = $item['id'];
            $allow = (bool) $item['local_sampler'];
            $tracer = new Tracer('svc');
            $tracer->sampler(static fn (string $name): bool => $allow);
            $inbound = $item['inbound'] ?? null;
            $span = $tracer->startRequest('GET /x', $inbound);
            self::assertNotNull($span, $id . ' 应返回 span ✓');
            self::assertSame((bool) $item['expect_sampled'], $span->sampled(), $id . ' 采样标记');
            if (isset($item['expect_trace_id'])) {
                self::assertSame($item['expect_trace_id'], $span->traceId(), $id . ' trace-id');
            }
            // 空串 = 无父（根）✓ —— null 与 "" 都算「无父」✓
            self::assertSame(
                $item['expect_parent_id'] ?? '',
                $span->parentId() ?? '',
                $id . ' parent-id'
            );
            // 结束时才导出 ✓ —— 先结束再数 ✓
            $tracer->end($span);
            self::assertCount((int) $item['expect_recorded'], $tracer->spans(), $id . ' 导出数');
        }
    }

    /** 逐条核对属性与状态 ✓（T14~T15 ✓ T20 ✓）。 */
    public function testCorpusAttribute(): void
    {
        foreach ($this->corpus()['attribute_cases'] as $item) {
            $id = $item['id'];
            $tracer = new Tracer('svc');
            $tracer->sampler(static fn (string $name): bool => true);
            $span = $tracer->startRequest('GET /x');
            self::assertNotNull($span);
            if (!empty($item['end_first'])) {
                // T14：先结束 ✓ 之后再写属性 ✓
                $tracer->end($span);
            }
            foreach ($item['attributes'] as $attribute) {
                if (!empty($item['mark_error'])) {
                    $span->markError($attribute['key'], $attribute['value']);
                } else {
                    $span->attribute($attribute['key'], $attribute['value']);
                }
            }
            foreach ($item['expect'] as $key => $want) {
                self::assertSame($want, $span->attributes()[$key] ?? null, $id . ' 属性 ' . $key);
            }
            if (isset($item['expect_status'])) {
                $want = $item['expect_status'] === 'error' ? 'error' : 'unset';
                self::assertSame($want, $span->status(), $id . ' 状态');
            }
        }
    }

    /** 逐条核对 ID 格式 ✓（T12~T13 ✓）。 */
    public function testCorpusId(): void
    {
        foreach ($this->corpus()['id_cases'] as $item) {
            $id = $item['id'];
            $traceId = TraceContext::newTraceId();
            $spanId = TraceContext::newSpanId();
            self::assertSame((int) $item['expect_trace_id_length'], strlen($traceId), $id . ' trace-id 长度');
            self::assertSame((int) $item['expect_span_id_length'], strlen($spanId), $id . ' span-id 长度');
            if (!empty($item['expect_not_all_zero'])) {
                self::assertNotSame(str_repeat('0', strlen($traceId)), $traceId, $id . ' trace-id 不能全零');
                self::assertNotSame(str_repeat('0', strlen($spanId)), $spanId, $id . ' span-id 不能全零');
            }
        }
    }
}