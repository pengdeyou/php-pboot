<?php

declare(strict_types=1);

namespace Pboot\Resilience;

/**
 * 重试策略 —— 行为规范 M14~M17 ✓。
 *
 * <p><strong>times 是总尝试次数</strong> ✓（含首次 ✓ M14 ✓）—— times=1 表示不重试 ✓。</p>
 */
final class Retry
{
    /** 总尝试次数 ✓（含首次 ✓ M14 ✓）。 */
    private int $times;

    /** 初始退避（毫秒 ✓ M15 ✓）。 */
    private int $backoffMillis;

    /** 只对幂等操作重试 ✓（M16 ✓ 默认 true ✓ 生产上更安全 ✓）。 */
    private bool $idempotentOnly;

    /**
     * @param int $times 总尝试次数（含首次 ✓ M14 ✓）
     * @param int $backoffMillis 初始退避（毫秒 ✓）
     * @param bool $idempotentOnly 只对幂等操作重试 ✓（M16 ✓）
     */
    public function __construct(int $times = 3, int $backoffMillis = 50, bool $idempotentOnly = true)
    {
        $this->times = $times > 0 ? $times : 1;
        $this->backoffMillis = $backoffMillis > 0 ? $backoffMillis : 50;
        $this->idempotentOnly = $idempotentOnly;
    }

    /**
     * 按策略执行 ✓（M14~M17 ✓）。
     *
     * @param callable(int): mixed $attempt 每次真正执行的函数 ✓（参数是第几次 ✓）
     * @param callable|null $fallback 全失败后的兜底 ✓（可为 null ✓）
     * @param bool $idempotent 本次操作是否幂等 ✓（非幂等且只重试幂等 → 不重试 ✓ M16 ✓）
     *
     * @return mixed 结果 ✓
     */
    public function do(callable $attempt, ?callable $fallback = null, bool $idempotent = true): mixed
    {
        // M16：只重试幂等操作 ✓（非幂等 → 只跑一次 ✓）
        $attempts = ($this->idempotentOnly && !$idempotent) ? 1 : $this->times;
        $lastError = null;
        for ($i = 0; $i < $attempts; $i++) {
            if ($i > 0) {
                // M15：退避**递增** ✓（指数退避 ✓）
                $shift = min($i - 1, 20);
                usleep($this->backoffMillis * 1000 * (1 << $shift));
            }
            try {
                return $attempt($i);
            } catch (\Throwable $error) {
                // M17：失败才重试 ✓
                $lastError = $error;
            }
        }
        if ($fallback !== null) {
            return $fallback($lastError);
        }
        if ($lastError !== null) {
            throw $lastError;
        }
        return null;
    }

    /** 总尝试次数 ✓（M14 ✓）。 */
    public function times(): int
    {
        return $this->times;
    }

    /** 初始退避（毫秒 ✓）。 */
    public function backoffMillis(): int
    {
        return $this->backoffMillis;
    }

    /** 是否只重试幂等操作 ✓（M16 ✓）。 */
    public function idempotentOnly(): bool
    {
        return $this->idempotentOnly;
    }
}
