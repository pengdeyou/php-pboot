<?php

declare(strict_types=1);

namespace Pboot\Resilience;

/**
 * 熔断器（三态：CLOSED / OPEN / HALF_OPEN）—— 行为规范 M01~M07 ✓。
 *
 * <p>判定口径是<strong>失败率 + 最小调用数</strong> ✓（M02 ✓）—— 不是连续失败计数 ✓
 * （连续计数会被"成功一次就清零"骗过去 ✓）。</p>
 *
 * <p><b>没有后台定时线程</b> ✓ —— 状态在每次调用前<strong>惰性推进</strong> ✓（M04 ✓）。</p>
 *
 * <p>熔断的目的不是「快速失败」本身，而是<strong>不让已经坏掉的下游继续被压</strong> ✓。</p>
 */
final class Breaker
{
    public const CLOSED = 'closed';
    public const OPEN = 'open';
    public const HALF_OPEN = 'half-open';

    /** 失败率阈值（百分比 1~100 ✓ M02 ✓）。 */
    private int $failureRateThreshold;

    /** 判定前的最小调用数 ✓（M02 ✓）。 */
    private int $minimumCalls;

    /** 打开持续时间 ✓（M03 ✓）。 */
    private int $cooldownSeconds;

    /** 半开状态最多试探调用数 ✓（M05 ✓）。 */
    private int $halfOpenMaxCalls;

    /** 当前状态 ✓。 */
    private string $state = self::CLOSED;

    /** 累计调用数 ✓。 */
    private int $calls = 0;

    /** 累计失败数 ✓。 */
    private int $failures = 0;

    /** 打开时刻 ✓。 */
    private int $openedAt = 0;

    /** 半开探针已用量 ✓。 */
    private int $probes = 0;

    /**
     * @param int $failureRateThreshold 失败率阈值百分比 ✓
     * @param int $minimumCalls 判定前的最小调用数 ✓
     * @param int $cooldownSeconds 打开持续时间（秒 ✓）
     * @param int $halfOpenMaxCalls 半开探针数 ✓
     */
    public function __construct(
        int $failureRateThreshold = 50,
        int $minimumCalls = 20,
        int $cooldownSeconds = 10,
        int $halfOpenMaxCalls = 3,
    ) {
        // M03：默认参数 ✓
        $this->failureRateThreshold = $failureRateThreshold > 0 ? $failureRateThreshold : 50;
        $this->minimumCalls = $minimumCalls > 0 ? $minimumCalls : 20;
        $this->cooldownSeconds = $cooldownSeconds > 0 ? $cooldownSeconds : 10;
        $this->halfOpenMaxCalls = $halfOpenMaxCalls > 0 ? $halfOpenMaxCalls : 3;
    }

    /**
     * 判断这次调用是否放行 ✓（M01 ✓ M04 ✓ M05 ✓ M07 ✓）。
     *
     * <p>打开时返回 false ✓ —— <strong>调用方不要打下游</strong> ✓。</p>
     */
    public function allow(): bool
    {
        $this->advance();
        if ($this->state === self::CLOSED) {
            return true;
        }
        if ($this->state === self::OPEN) {
            return false;
        }
        // 半开 ✓
        if ($this->probes >= $this->halfOpenMaxCalls) {
            return false;
        }
        $this->probes++;
        return true;
    }

    /** 记一次成功 ✓（M05 ✓ M06 ✓）。 */
    public function recordSuccess(): void
    {
        // M04：记结果前也**惰性推进** ✓（否则冷却期到了但状态还是 open ✗）
        $this->advance();
        if ($this->state === self::HALF_OPEN) {
            $this->reset();
            $this->state = self::CLOSED;
            return;
        }
        if ($this->state === self::CLOSED) {
            $this->calls++;
            // M02：失败率要**持续评估** ✓ —— 成功也可能是"最后一次触发" ✓
            if ($this->calls >= $this->minimumCalls
                && intdiv($this->failures * 100, $this->calls) >= $this->failureRateThreshold) {
                $this->trip();
            }
        }
    }

    /** 记一次失败 ✓（M02 ✓）。 */
    public function recordFailure(): void
    {
        // M04：记结果前也**惰性推进** ✓
        $this->advance();
        if ($this->state === self::HALF_OPEN) {
            $this->trip();
            return;
        }
        $this->calls++;
        $this->failures++;
        // M02：累计调用数 ≥ 最小调用数 **且** 失败率 ≥ 阈值 → 打开 ✓
        if ($this->calls >= $this->minimumCalls
            && intdiv($this->failures * 100, $this->calls) >= $this->failureRateThreshold) {
            $this->trip();
        }
    }

    /** 当前状态 ✓（读取时也**惰性推进** ✓ M04 ✓）。 */
    public function state(): string
    {
        $this->advance();
        return $this->state;
    }

    /** 累计调用数 ✓。 */
    public function calls(): int
    {
        return $this->calls;
    }

    /** 累计失败数 ✓。 */
    public function failures(): int
    {
        return $this->failures;
    }

    /** 失败率阈值 ✓（M03 ✓）。 */
    public function failureRateThreshold(): int
    {
        return $this->failureRateThreshold;
    }

    /** 最小调用数 ✓（M03 ✓）。 */
    public function minimumCalls(): int
    {
        return $this->minimumCalls;
    }

    /** 冷却期（秒 ✓ M03 ✓）。 */
    public function cooldownSeconds(): int
    {
        return $this->cooldownSeconds;
    }

    /** 半开探针数 ✓（M03 ✓）。 */
    public function halfOpenMaxCalls(): int
    {
        return $this->halfOpenMaxCalls;
    }

    /** 强制重置为 closed ✓（运维/测试用 ✓ M06 ✓）。 */
    public function resetState(): void
    {
        $this->reset();
        $this->state = self::CLOSED;
    }

    /** 惰性推进 ✓（M04 ✓）。 */
    private function advance(): void
    {
        if ($this->state === self::OPEN
            && (time() - $this->openedAt) >= $this->cooldownSeconds) {
            $this->state = self::HALF_OPEN;
            $this->probes = 0;
        }
    }

    /** 打开熔断 ✓。 */
    private function trip(): void
    {
        $this->state = self::OPEN;
        $this->openedAt = time();
        $this->probes = 0;
    }

    /** 清空统计 ✓（M06 ✓）。 */
    private function reset(): void
    {
        $this->calls = 0;
        $this->failures = 0;
        $this->probes = 0;
    }
}
