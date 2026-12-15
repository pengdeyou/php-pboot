<?php

declare(strict_types=1);

namespace Hboot\Server;

use Hboot\Request;
use Hboot\Response;
use Hboot\ResponseEmitter;

/**
 * Swoole 运行器。
 *
 * <p>常驻进程 + 协程并发：</p>
 * <pre>{@code
 * $app = new Application();
 * $app->include(ItemController::class);
 * (new SwooleRunner(host: '0.0.0.0', port: 9501))->serve($app);
 * }</pre>
 *
 * <p><b>协程下的注意事项</b>：进程常驻，容器里的单例会被所有请求共享。
 * 需要「每请求一个」的依赖（数据库连接、请求上下文）请用
 * {@see \Hboot\Container::setScoped()} 注册 —— 运行器会在每个请求结束后清理。</p>
 */
final class SwooleRunner implements RunnerInterface
{
    public function __construct(
        private readonly string $host = '0.0.0.0',
        private readonly int $port = 9501,
        private readonly int $workers = 4,
        private readonly bool $debug = false,
    ) {
    }

    /**
     * 用 Swoole HTTP 服务器承载应用。
     */
    public function serve(\Hboot\Application $app): void
    {
        if (!extension_loaded('swoole')) {
            throw new \RuntimeException('SwooleRunner 需要 Swoole 扩展（ext-swoole）');
        }

        $server = new \Swoole\Http\Server($this->host, $this->port);
        $server->set([
            'worker_num' => $this->workers,
            'enable_coroutine' => true,
            // SIGTERM 后最多给 worker 30s 收尾（未完成请求会被强制结束）
            'max_wait_time' => 30,
        ]);

        // Swoole 的 start() 内部会进入事件循环：用 Swoole\Process::signal 在 master 进程
        // 捕获 SIGTERM/SIGINT，转成 server->shutdown()（停止接收新连接，等存量请求完成）。
        $shutdown = new GracefulShutdown();
        $shutdown->onStop(static function () use ($app): void {
            $app->reset();
        });
        if (class_exists(\Swoole\Process::class) && method_exists(\Swoole\Process::class, 'signal')) {
            foreach (GracefulShutdown::SIGNALS as $signal) {
                \Swoole\Process::signal($signal, static function (int $received) use ($server, $shutdown): void {
                    $shutdown->requestStop($received);
                    $server->shutdown();
                });
            }
        }

        $server->on('request', function (object $request, object $response) use ($app): void {
            try {
                $hbootRequest = Request::fromSwoole($request);
                $hbootResponse = $app->handle($hbootRequest);
            } catch (\Throwable $e) {
                $hbootResponse = $this->debug
                    ? Response::json(['detail' => $e->getMessage(), 'exception' => $e::class], 500)
                    : Response::json(['detail' => 'Internal Server Error'], 500);
            } finally {
                // 常驻进程：每请求结束清理请求级依赖
                $app->reset();
            }

            $response->status($hbootResponse->status);
            foreach ($hbootResponse->headers as $name => $value) {
                $response->header($name, $value);
            }
            $response->end($hbootResponse->body());
        });

        // 优雅停机：worker 退出前清理请求级依赖
        $server->on('WorkerStop', function () use ($app): void {
            $app->reset();
        });
        $server->on('Shutdown', function () use ($app): void {
            $app->reset();
        });

        $server->start();       // start() 内部即等待 worker 退出（Swoole 无 Server::wait()）
        $shutdown->shutdown();  // 幂等：最终清理（事件回调已经 reset 过也不重复）
    }

    public function run(callable $handler): void
    {
        if (!extension_loaded('swoole')) {
            throw new \RuntimeException('SwooleRunner 需要 Swoole 扩展（ext-swoole）');
        }

        $server = new \Swoole\Http\Server($this->host, $this->port);
        $server->set(['worker_num' => $this->workers, 'enable_coroutine' => true]);
        $server->on('request', static function (object $request, object $response) use ($handler): void {
            $hbootResponse = $handler(Request::fromSwoole($request));
            $response->status($hbootResponse->status);
            foreach ($hbootResponse->headers as $name => $value) {
                $response->header($name, $value);
            }
            $response->end($hbootResponse->body());
        });
        $server->start();
    }
}
