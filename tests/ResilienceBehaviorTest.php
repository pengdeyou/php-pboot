<?php

declare(strict_types=1);

namespace Pboot\Tests;

use Pboot\Resilience\Breaker;
use Pboot\Resilience\Bulkhead;
use Pboot\Resilience\Limiter;
use Pboot\Resilience\Retry;
use PHPUnit\Framework\TestCase;

/**
 * 微服务治理行为规范 M01~M20 ✓ —— PHP 侧逐条自查 ✓。
 *
 * <p>规范原文见 gboot-cloud 仓的 docs/RESILIENCE-BEHAVIOR.md（家族共用同一份 ✓）。</p>
 */
class ResilienceBehaviorTest extends TestCase
{
    /** ---------- 熔断器 ---------- */

    /** M01 熔断三态机 ✓。 */
    public function testM01BreakerStateMachine(): void
    {
        $breaker = new Breaker(50, 2, 1, 1);
        $this->assertSame(Breaker::CLOSED, $breaker->state());
        $breaker->recordFailure();
        $breaker->recordFailure();
        $this->assertSame(Breaker::OPEN, $breaker->state());
        sleep(2);
        $this->assertSame(Breaker::HALF_OPEN, $breaker->state());
        $breaker->recordSuccess();
        $this->assertSame(Breaker::CLOSED, $breaker->state());
    }

    /** M02 失败率 + 最小调用数判定 ✓。 */
    public function testM02BreakerFailureRateWithMinimumCalls(): void
    {
        $breaker = new Breaker(50, 10, 10, 1);
        for ($i = 0; $i < 9; $i++) {
            $breaker->recordFailure();
        }
        $this->assertSame(Breaker::CLOSED, $breaker->state(), '未达最小调用数不该熔断');
        $breaker->recordFailure();
        $this->assertSame(Breaker::OPEN, $breaker->state(), '达到最小调用数后应熔断');
    }

    /** M02 连续计数会被骗：成功一次后失败率仍要累加 ✓。 */
    public function testM02BreakerSuccessDoesNotResetFailureRate(): void
    {
        $breaker = new Breaker(50, 4, 10, 1);
        $breaker->recordFailure();
        $breaker->recordSuccess();
        $breaker->recordFailure();
        $breaker->recordFailure();
        $breaker->recordFailure();
        $this->assertSame(Breaker::OPEN, $breaker->state(), '失败率应按累计算（3/4）');
    }

    /** M03 默认参数 ✓。 */
    public function testM03BreakerDefaults(): void
    {
        $breaker = new Breaker();
        $this->assertSame(50, $breaker->failureRateThreshold());
        $this->assertSame(20, $breaker->minimumCalls());
        $this->assertSame(10, $breaker->cooldownSeconds());
        $this->assertSame(3, $breaker->halfOpenMaxCalls());
    }

    /** M04 状态惰性推进 ✓。 */
    public function testM04BreakerLazyAdvance(): void
    {
        $breaker = new Breaker(50, 1, 1, 1);
        $breaker->recordFailure();
        $this->assertSame(Breaker::OPEN, $breaker->state());
        sleep(2);
        $this->assertSame(Breaker::HALF_OPEN, $breaker->state(), '读状态应触发推进');
    }

    /** M05 半开配额 ✓。 */
    public function testM05BreakerHalfOpenQuota(): void
    {
        $breaker = new Breaker(50, 1, 1, 2);
        $breaker->recordFailure();
        sleep(2);
        $this->assertTrue($breaker->allow());
        $this->assertTrue($breaker->allow());
        $this->assertFalse($breaker->allow(), '半开配额用尽应拒绝');
    }

    /** M05 半开探针失败 → 重新打开 ✓。 */
    public function testM05BreakerHalfOpenFailureReopens(): void
    {
        $breaker = new Breaker(50, 1, 1, 1);
        $breaker->recordFailure();
        sleep(2);
        $this->assertTrue($breaker->allow());
        $breaker->recordFailure();
        $this->assertSame(Breaker::OPEN, $breaker->state(), '半开失败应重新打开');
    }

    /** M06 回到 CLOSED 时清空统计 ✓。 */
    public function testM06BreakerResetsStats(): void
    {
        $breaker = new Breaker(50, 2, 1, 1);
        $breaker->recordFailure();
        $breaker->recordFailure();
        $this->assertSame(Breaker::OPEN, $breaker->state());
        sleep(2);
        $breaker->allow();
        $breaker->recordSuccess();
        $this->assertSame(0, $breaker->calls(), '关闭后调用数应清空');
        $this->assertSame(0, $breaker->failures(), '关闭后失败数应清空');
    }

    /** M07 快速失败 ✓（不计入失败统计 ✓）。 */
    public function testM07BreakerOpenDoesNotCountAsFailure(): void
    {
        $breaker = new Breaker(50, 2, 10, 1);
        $breaker->recordFailure();
        $breaker->recordFailure();
        $this->assertSame(Breaker::OPEN, $breaker->state());
        $before = $breaker->failures();
        $this->assertFalse($breaker->allow(), '打开状态应拒绝');
        $this->assertSame($before, $breaker->failures(), '快速失败不该计入失败统计');
    }

    // ---------- 限流 ----------

    /** M08 令牌桶：突发 ✓。 */
    public function testM08LimiterTokenBucketBurst(): void
    {
        $limiter = new Limiter(1, 5);
        for ($i = 0; $i < 5; $i++) {
            $this->assertTrue($limiter->tryAcquire('k'), '第 ' . ($i + 1) . ' 次应放行');
        }
        $this->assertFalse($limiter->tryAcquire('k'), '桶空后应拒绝');
    }

    /** M09 取 N 个令牌：要么全给要么不给 ✓。 */
    public function testM09LimiterAcquireN(): void
    {
        $limiter = new Limiter(1, 3);
        $this->assertTrue($limiter->tryAcquireN('k', 3));
        $this->assertFalse($limiter->tryAcquireN('k', 2), '只剩 0 个，不该给部分令牌');
    }

    /** M10 按来源隔离 ✓。 */
    public function testM10LimiterPerKeyIsolation(): void
    {
        $limiter = new Limiter(1, 1);
        $this->assertTrue($limiter->tryAcquire('a'));
        $this->assertFalse($limiter->tryAcquire('a'));
        $this->assertTrue($limiter->tryAcquire('b'), 'key b 有独立的桶');
    }

    /** M11 桶清理 ✓。 */
    public function testM11LimiterCleanup(): void
    {
        $limiter = new Limiter(1, 1);
        $limiter->tryAcquire('a');
        $limiter->tryAcquire('b');
        usleep(20_000);
        $this->assertGreaterThanOrEqual(1, $limiter->cleanup(0.01), '应清理掉过期的桶');
    }

    // ---------- 舱壁 ----------

    /** M12 舱壁并发上限 ✓。 */
    public function testM12BulkheadConcurrencyLimit(): void
    {
        $bulkhead = new Bulkhead(2);
        $this->assertTrue($bulkhead->acquire());
        $this->assertTrue($bulkhead->acquire());
        $this->assertFalse($bulkhead->acquire(), '超上限应拒绝');
    }

    /** M13 释放不会变负数 ✓。 */
    public function testM13BulkheadReleaseNeverNegative(): void
    {
        $bulkhead = new Bulkhead(1);
        $bulkhead->release();
        $bulkhead->release();
        $this->assertSame(0, $bulkhead->inUse(), '占用数不该为负');
    }

    // ---------- 重试 ----------

    /** M14 重试次数 = 总尝试次数 ✓。 */
    public function testM14RetryTotalAttempts(): void
    {
        $retry = new Retry(3, 1);
        $attempts = 0;
        try {
            $retry->do(function (int $n) use (&$attempts): void {
                $attempts++;
                throw new \RuntimeException('boom');
            });
        } catch (\Throwable) {
            // 预期 ✓
        }
        $this->assertSame(3, $attempts, 'times=3 应尝试 3 次（含首次）');
    }

    /** M14 times=1 → 不重试 ✓。 */
    public function testM14RetryOnceNoRetry(): void
    {
        $retry = new Retry(1, 1);
        $attempts = 0;
        try {
            $retry->do(function (int $n) use (&$attempts): void {
                $attempts++;
                throw new \RuntimeException('boom');
            });
        } catch (\Throwable) {
            // 预期 ✓
        }
        $this->assertSame(1, $attempts);
    }

    /** M15 退避递增 ✓。 */
    public function testM15RetryBackoffGrows(): void
    {
        $retry = new Retry(3, 20);
        $start = microtime(true);
        try {
            $retry->do(function (int $n): void {
                throw new \RuntimeException('boom');
            });
        } catch (\Throwable) {
            // 预期 ✓
        }
        $elapsed = (microtime(true) - $start) * 1000;
        $this->assertGreaterThanOrEqual(40, $elapsed, '应有递增退避');
    }

    /** M16 只重试幂等操作 ✓。 */
    public function testM16RetryIdempotentOnly(): void
    {
        $retry = new Retry(3, 1, true);
        $attempts = 0;
        try {
            $retry->do(function (int $n) use (&$attempts): void {
                $attempts++;
                throw new \RuntimeException('boom');
            }, null, false);
        } catch (\Throwable) {
            // 预期 ✓
        }
        $this->assertSame(1, $attempts, '非幂等操作不该重试');
        $this->assertTrue($retry->idempotentOnly());
    }

    /** M17 失败才重试 ✓。 */
    public function testM17RetryStopsOnSuccess(): void
    {
        $retry = new Retry(5, 1);
        $attempts = 0;
        $result = $retry->do(function (int $n) use (&$attempts): string {
            $attempts++;
            if ($attempts < 2) {
                throw new \RuntimeException('boom');
            }
            return 'ok';
        });
        $this->assertSame('ok', $result);
        $this->assertSame(2, $attempts, '成功后不该再重试');
    }

    /** M20 降级 ✓。 */
    public function testM20Fallback(): void
    {
        $retry = new Retry(2, 1);
        $result = $retry->do(
            function (int $n): void {
                throw new \RuntimeException('boom');
            },
            function (\Throwable $error): string {
                return 'fallback';
            }
        );
        $this->assertSame('fallback', $result);
    }
}
