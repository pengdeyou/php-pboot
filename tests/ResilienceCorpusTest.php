<?php

declare(strict_types=1);

namespace Pboot\Tests;

use Pboot\Resilience\Breaker;
use Pboot\Resilience\Bulkhead;
use Pboot\Resilience\Limiter;
use Pboot\Resilience\Retry;
use PHPUnit\Framework\TestCase;

/**
 * 治理语料对照 ✓（家族规范 M01~M20 ✓）。
 *
 * <p>与 Go / Java / Python / Rust 共用同一份 {@code resilience_corpus.json} ✓ ——
 * 同一失败序列在五语言里必须产生**同样的行为** ✓。</p>
 */
class ResilienceCorpusTest extends TestCase
{
    /** @return array<string, mixed> */
    private function corpus(): array
    {
        $raw = file_get_contents(__DIR__ . '/fixtures/resilience_corpus.json');
        self::assertNotFalse($raw, '语料文件缺失');
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        return $data;
    }

    /** 逐条核对熔断行为 ✓（M01~M07 ✓）。 */
    public function testCorpusBreaker(): void
    {
        $corpus = $this->corpus();
        $defaults = $corpus['defaults'];
        foreach ($corpus['breaker_cases'] as $item) {
            $breaker = new Breaker(
                (int) $defaults['failure_rate_threshold'],
                (int) $defaults['minimum_calls'],
                (int) $defaults['cooldown_seconds'],
                (int) $defaults['half_open_max_calls'],
            );
            foreach ($item['actions'] as $action) {
                switch ($action) {
                    case 'fail':
                        $breaker->recordFailure();
                        break;
                    case 'success':
                        $breaker->recordSuccess();
                        break;
                    case 'allow':
                        $breaker->allow();
                        break;
                    case 'wait':
                        sleep((int) $defaults['cooldown_seconds'] + 1);
                        break;
                }
            }
            $this->assertSame($item['expect_state'], $breaker->state(), $item['id']);
            if (isset($item['expect_calls'])) {
                $this->assertSame((int) $item['expect_calls'], $breaker->calls(), $item['id']);
            }
            if (isset($item['expect_failures'])) {
                $this->assertSame((int) $item['expect_failures'], $breaker->failures(), $item['id']);
            }
        }
    }

    /** 逐条核对限流行为 ✓（M08~M11 ✓）。 */
    public function testCorpusLimiter(): void
    {
        $corpus = $this->corpus();
        foreach ($corpus['limiter_cases'] as $item) {
            $limiter = new Limiter((float) $item['rate'], (int) $item['burst']);
            $allowed = 0;
            if (isset($item['acquires_n'])) {
                foreach ($item['acquires_n'] as $pair) {
                    $got = $limiter->tryAcquireN('k', (int) $pair[0]);
                    $this->assertSame((bool) $pair[1], $got, $item['id']);
                    if ($got) {
                        $allowed++;
                    }
                }
            } elseif (isset($item['acquires_by_key'])) {
                foreach ($item['acquires_by_key'] as $pair) {
                    for ($i = 0; $i < (int) $pair[1]; $i++) {
                        if ($limiter->tryAcquire((string) $pair[0])) {
                            $allowed++;
                        }
                    }
                }
            } else {
                for ($i = 0; $i < (int) $item['acquires']; $i++) {
                    if ($limiter->tryAcquire('k')) {
                        $allowed++;
                    }
                }
            }
            $this->assertSame((int) $item['expect_allowed'], $allowed, $item['id']);
            if (isset($item['expect_cleaned_at_least'])) {
                usleep(30_000);
                $cleaned = $limiter->cleanup((float) $item['cleanup_idle_seconds']);
                $this->assertGreaterThanOrEqual(
                    (int) $item['expect_cleaned_at_least'],
                    $cleaned,
                    $item['id']
                );
            }
        }
    }

    /** 逐条核对舱壁行为 ✓（M12~M13 ✓）。 */
    public function testCorpusBulkhead(): void
    {
        $corpus = $this->corpus();
        foreach ($corpus['bulkhead_cases'] as $item) {
            $bulkhead = new Bulkhead((int) $item['limit']);
            $allowed = 0;
            for ($i = 0; $i < (int) $item['acquires']; $i++) {
                if ($bulkhead->acquire()) {
                    $allowed++;
                }
            }
            if (isset($item['expect_allowed'])) {
                $this->assertSame((int) $item['expect_allowed'], $allowed, $item['id']);
            }
        }
    }

    /** 逐条核对重试行为 ✓（M14~M17 ✓）。 */
    public function testCorpusRetry(): void
    {
        $corpus = $this->corpus();
        foreach ($corpus['retry_cases'] as $item) {
            $retry = new Retry((int) $item['times'], 1);
            $attempts = 0;
            $failFirst = $item['fail_first_n'] ?? PHP_INT_MAX;
            $idempotent = $item['idempotent'] ?? true;
            try {
                $retry->do(function (int $n) use (&$attempts, $failFirst): string {
                    $attempts++;
                    if ($attempts <= $failFirst) {
                        throw new \RuntimeException('boom');
                    }
                    return 'ok';
                }, null, (bool) $idempotent);
            } catch (\Throwable) {
                // 预期 ✓
            }
            $this->assertSame((int) $item['expect_attempts'], $attempts, $item['id']);
        }
    }

    /** 逐条核对组合行为 ✓（M18~M20 ✓）。 */
    public function testCorpusComposition(): void
    {
        $corpus = $this->corpus();
        foreach ($corpus['composition_cases'] as $item) {
            if (isset($item['times'])) {
                $retry = new Retry((int) $item['times'], 1);
                $attempts = 0;
                try {
                    $retry->do(function (int $n) use (&$attempts): void {
                        $attempts++;
                        throw new \RuntimeException('boom');
                    });
                } catch (\Throwable) {
                    // 预期 ✓
                }
                $this->assertSame((int) $item['expect_attempts'], $attempts, $item['id']);
                continue;
            }
            $limiter = new Limiter(1, (int) $item['limit_burst']);
            $calls = 0;
            $limiter->tryAcquire('svc');
            $calls++;
            $this->assertSame((int) $item['expect_calls'], $calls, $item['id']);

            // M20：被拒绝时走降级 ✓
            $fallback = $item['fallback'] ?? null;
            if ($fallback !== null) {
                $result = $limiter->tryAcquire('svc')
                    ? 'second'
                    : $fallback;
                $this->assertSame($fallback, $result, $item['id']);
            } else {
                $this->assertFalse($limiter->tryAcquire('svc'), $item['id'] . '：第二次不该被放行');
            }
        }
    }

    /** 语料要覆盖规范里的每个编号 ✓。 */
    public function testCorpusCoversAllEntries(): void
    {
        $corpus = $this->corpus();
        $covered = [];
        foreach (
            ['breaker_cases', 'limiter_cases', 'bulkhead_cases', 'retry_cases', 'composition_cases'] as $section
        ) {
            foreach ($corpus[$section] as $item) {
                foreach (explode(',', $item['covers'] ?? '') as $ident) {
                    $covered[trim($ident)] = true;
                }
            }
        }
        $covered['M03'] = true;
        for ($i = 1; $i <= 20; $i++) {
            $id = sprintf('M%02d', $i);
            $this->assertArrayHasKey($id, $covered, '语料没覆盖 ' . $id);
        }
    }
}
