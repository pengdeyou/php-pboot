<?php

declare(strict_types=1);

namespace Hboot\Server;

/**
 * 优雅停机。
 *
 * <p>常驻进程（Swoole / Workerman / 自建循环）收到 SIGTERM / SIGINT 时，
 * 应当：停止接收新请求 → 等当前请求处理完 → 清理资源 → 退出。</p>
 *
 * <pre>{@code
 * $shutdown = new GracefulShutdown();
 * $shutdown->onStop(function () use ($app): void {
 *     $app->reset();          // 清理请求级依赖
 * });
 *
 * while (!$shutdown->shouldStop()) {
 *     handleOneRequest();
 * }
 * $shutdown->shutdown();       // 执行退出前的清理
 * }</pre>
 *
 * <p>依赖 {@code ext-pcntl}（CLI 环境默认带；部分 PHP-FPM 编译不带）。</p>
 */
final class GracefulShutdown
{
    /** 默认监听的信号。 */
    public const SIGNALS = [SIGTERM, SIGINT];

    /** @var array<int, callable> 各信号的处理器 */
    private array $handlers = [];

    /** @var callable[] 停机时要执行的清理动作 */
    private array $cleanup = [];

    private bool $stopping = false;

    /** 是否安装了信号处理。 */
    public static function available(): bool
    {
        return function_exists('pcntl_signal') && function_exists('pcntl_async_signals');
    }

    /**
     * 注册信号处理。
     *
     * @param int[] $signals 信号列表
     */
    public function listen(array $signals = self::SIGNALS): self
    {
        if (!self::available()) {
            return $this;
        }

        pcntl_async_signals(true);
        foreach ($signals as $signal) {
            pcntl_signal($signal, function (int $received): void {
                $this->stopping = true;
                foreach ($this->handlers[$received] ?? [] as $handler) {
                    $handler($received);
                }
            });
        }

        return $this;
    }

    /**
     * 注册某个信号被收到时的回调。
     *
     * @param int $signal 信号
     * @param callable(int): void $handler 回调
     */
    public function onSignal(int $signal, callable $handler): self
    {
        $this->handlers[$signal][] = $handler;
        return $this;
    }

    /**
     * 注册停机清理动作（先注册先执行）。
     */
    public function onStop(callable $cleanup): self
    {
        $this->cleanup[] = $cleanup;
        return $this;
    }

    /** 是否已收到停机信号。 */
    public function shouldStop(): bool
    {
        return $this->stopping;
    }

    /**
     * 主动请求停机（信号处理器、管理接口、测试都可调）。
     *
     * <p>会触发 {@see onSignal()} 注册的回调；多次调用只触发一次。</p>
     */
    public function requestStop(int $signal = SIGTERM): void
    {
        if ($this->stopping) {
            return;
        }
        $this->stopping = true;
        foreach ($this->handlers[$signal] ?? [] as $handler) {
            $handler($signal);
        }
    }

    /**
     * 阻塞等待停机信号（自建循环用）。
     *
     * <p>每轮分发待处理信号，避免只装了处理器却没人 dispatch；
     * 收到信号或超时后返回。超时不代表停机，只是不再等待。</p>
     *
     * @param float|null $timeout 最长等待秒数；null 表示无限等待
     * @return bool 是否因停机信号而结束等待
     */
    public function wait(?float $timeout = null): bool
    {
        $deadline = $timeout === null ? null : microtime(true) + $timeout;

        while (!$this->stopping) {
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }
            if ($deadline !== null && microtime(true) >= $deadline) {
                return false;
            }
            usleep(20_000); // 20ms：响应及时又不空转烧 CPU
        }

        return true;
    }

    /**
     * 执行清理动作（幂等）。
     */
    public function shutdown(): void
    {
        foreach ($this->cleanup as $cleanup) {
            $cleanup();
        }
        $this->cleanup = [];
    }
}
