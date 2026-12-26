<?php

declare(strict_types=1);

namespace Pboot\Distributed;

use RuntimeException;

/**
 * 分布式 ID 生成器（雪花算法，零依赖）—— 行为规范 Y01~Y20 ✓。
 *
 * <p>64 位布局 ✓：1 位符号 + 41 位毫秒时间戳（相对 epoch ✓）+ 10 位机器号 +
 * 12 位序列号 ✓ —— 单机每毫秒 4096 个 ✓ 全局趋势递增 ✓ 不重复 ✓。</p>
 *
 * <p><b>与 Go / Java / Python 侧逐位一致</b> ✓ —— 同一个 ID 在四种语言里都能解析出
 * 时间与机器号 ✓（家族规范 Y01~Y20 ✓）。</p>
 *
 * <p>⚠️ <b>PHP 的 int 是 64 位有符号</b> ✓ —— 41 位时间戳意味着 ID 最高到
 * {@see PHP_INT_MAX} ✓ —— 因此：</p>
 * <ul>
 *   <li>epoch 必须是<b>近期</b>的 ✓ —— 2024-01-01 起算可用到 2093 年 ✓</li>
 *   <li>ID 落在 <b>正数</b>区间 ✓ —— 符号位恒为 0 ✓</li>
 *   <li>跨语言传递建议用<b>字符串</b> ✓ —— JSON 数字在 JS 侧会丢精度 ✓</li>
 * </ul>
 *
 * <p>时钟回拨 ✓（与家族同口径 ✓ Y08~Y10 ✓）：</p>
 * <ul>
 *   <li>回拨 ≤ 5 秒 → <b>沿用上次时间戳</b> ✓ 序列号继续递增 ✓ 不阻塞 ✓</li>
 *   <li>回拨 &gt; 5 秒 → <b>拒绝生成并抛异常</b> ✓（宁可报错也不重复 ✓）</li>
 * </ul>
 */
final class Snowflake
{
    /** 起始时间戳：2024-01-01T00:00:00Z ✓（与家族其他语言一致 ✓）。 */
    public const EPOCH = 1704067200000;

    /** 机器 ID 位数 ✓。 */
    public const WORKER_BITS = 10;

    /** 序列号位数 ✓。 */
    public const SEQUENCE_BITS = 12;

    /** 机器 ID 上限（1023 ✓）。 */
    public const MAX_WORKER = 1023;

    /** 序列号上限（4095 ✓）。 */
    public const MAX_SEQUENCE = 4095;

    /** 时钟回拨容忍上限（毫秒 ✓）—— 超过则拒绝生成 ✓（家族规范 Y08/Y09 ✓）。 */
    public const MAX_BACKWARDS_MS = 5000;

    private int $lastTimestamp = -1;

    private int $sequence = 0;

    /** @var int 机器 ID ✓ */
    private int $workerId;

    /** @var int 起始时间戳 ✓ */
    private readonly int $epoch;

    /** @var int 时钟回拨容忍上限（毫秒 ✓） */
    private readonly int $maxBackwardsMs;

    /** @var ?callable 当前时间提供者（返回秒，浮点 ✓）—— 测试可注入 ✓；null 用系统时间 ✓ */
    private $clock;

    /**
     * @param int    $workerId         机器 ID（0~1023 ✓ 集群内唯一 ✓）
     * @param int    $epoch            起始时间戳（毫秒 ✓）
     * @param int    $maxBackwardsMs   时钟回拨容忍上限（毫秒 ✓）
     * @param ?callable $clock         当前时间提供者（返回秒，浮点 ✓）—— 测试可注入 ✓；null 用系统时间 ✓
     */
    public function __construct(
        int $workerId,
        int $epoch = self::EPOCH,
        int $maxBackwardsMs = self::MAX_BACKWARDS_MS,
        ?callable $clock = null,
    ) {
        // 越界取低位而不是抛异常 ✓（避免启动直接崩 ✓ —— 但仍要保证集群内不重复 ✓）
        $this->workerId = ($workerId < 0 || $workerId > self::MAX_WORKER)
            ? ($workerId & self::MAX_WORKER)
            : $workerId;
        $this->epoch = $epoch;
        $this->maxBackwardsMs = $maxBackwardsMs;
        $this->clock = $clock;
    }

    /**
     * @return int 机器 ID ✓
     */
    public function workerId(): int
    {
        return $this->workerId;
    }

    /**
     * @return int 起始时间戳 ✓
     */
    public function epoch(): int
    {
        return $this->epoch;
    }

    /**
     * 生成下一个 ID ✓。
     *
     * @throws RuntimeException 时钟回拨超过容忍值时抛出 ✓（拒绝生成 ✓ 不产生重复 ID ✓）
     *
     * @return int 雪花 ID ✓（正数 ✓）
     */
    public function nextId(): int
    {
        $now = $this->nowMs();

        if ($now < $this->lastTimestamp) {
            $drift = $this->lastTimestamp - $now;
            if ($drift > $this->maxBackwardsMs) {
                throw new RuntimeException(sprintf(
                    '时钟回拨 %dms，超过容忍值 %dms；拒绝生成 ID，避免重复',
                    $drift,
                    $this->maxBackwardsMs
                ));
            }
            // Y08：沿用上次时间戳 ✓（不等待 ✓ 不阻塞请求 ✓ —— 与 Go / Java / Python 同口径 ✓）
            $now = $this->lastTimestamp;
        }

        if ($now === $this->lastTimestamp) {
            $this->sequence = ($this->sequence + 1) & self::MAX_SEQUENCE;
            if ($this->sequence === 0) {
                // 当前毫秒序列耗尽 → 自旋到下一毫秒 ✓
                $now = $this->waitNextMillis($this->lastTimestamp);
            }
        } else {
            $this->sequence = 0;
        }
        $this->lastTimestamp = $now;

        return (($now - $this->epoch) << (self::WORKER_BITS + self::SEQUENCE_BITS))
            | ($this->workerId << self::SEQUENCE_BITS)
            | $this->sequence;
    }

    /**
     * 生成字符串形式的 ID ✓（跨语言传递用 ✓ —— JSON 数字在 JS 侧会丢精度 ✓）。
     *
     * @throws RuntimeException 时钟回拨超过容忍值时抛出 ✓
     *
     * @return string 十进制字符串 ✓
     */
    public function nextIdAsString(): string
    {
        return (string) $this->nextId();
    }

    /**
     * 解析 ID 里的时间戳 ✓（对齐 Java 的 timestampOf ✓）。
     *
     * @param int $id    雪花 ID ✓
     * @param int $epoch 起始时间戳 ✓
     *
     * @return int 生成时间（毫秒 ✓）
     */
    public static function timestampOf(int $id, int $epoch = self::EPOCH): int
    {
        return ($id >> (self::WORKER_BITS + self::SEQUENCE_BITS)) + $epoch;
    }

    /**
     * 解析 ID 里的机器号 ✓（对齐 Java 的 workerIdOf ✓）。
     *
     * @param int $id 雪花 ID ✓
     *
     * @return int 机器号 ✓
     */
    public static function workerIdOf(int $id): int
    {
        return ($id >> self::SEQUENCE_BITS) & self::MAX_WORKER;
    }

    /**
     * 解析 ID 里的序列号 ✓（家族规范 Y18 ✓ —— 排查用 ✓）。
     *
     * @param int $id 雪花 ID ✓
     *
     * @return int 序列号 ✓
     */
    public static function sequenceOf(int $id): int
    {
        return $id & self::MAX_SEQUENCE;
    }

    /**
     * 当前时间（毫秒 ✓）。
     *
     * @return int 毫秒时间戳 ✓
     */
    private function nowMs(): int
    {
        if ($this->clock !== null) {
            return (int) (($this->clock)() * 1000);
        }
        return (int) floor(microtime(true) * 1000);
    }

    /**
     * 自旋到下一毫秒 ✓（序列号耗尽时用 ✓）。
     *
     * <p>最多等 5 毫秒 ✓ —— 假时钟 / 冻结时钟下不做无限等待 ✓
     * 而是直接用目标值 ✓ 保证 ID 单调递增且不重复 ✓（与家族其他语言同口径 ✓）。</p>
     *
     * @param int $last 上次的时间戳 ✓
     *
     * @return int 新的时间戳 ✓
     */
    private function waitNextMillis(int $last): int
    {
        $deadline = microtime(true) + 0.005;
        $now = $this->nowMs();
        while ($now <= $last && microtime(true) < $deadline) {
            usleep(200);
            $now = $this->nowMs();
        }
        return $now <= $last ? $last + 1 : $now;
    }
}
