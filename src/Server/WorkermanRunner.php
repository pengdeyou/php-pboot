<?php

declare(strict_types=1);

namespace Pboot\Server;

use Pboot\Request;
use Pboot\Response;

/**
 * Workerman 运行器。
 *
 * <p>常驻进程 + 事件驱动：</p>
 * <pre>{@code
 * $app = new Application();
 * $app->include(ItemController::class);
 * (new WorkermanRunner())->serve($app);
 * }</pre>
 *
 * <p>与 Swoole 同样的注意点：进程常驻，容器里的单例会被所有请求共享，
 * 需要「每请求一个」的依赖请用 {@see \Pboot\Container::setScoped()} 注册。</p>
 */
final class WorkermanRunner implements RunnerInterface
{
    public function __construct(
        private readonly string $listen = 'http://0.0.0.0:8080',
        private readonly int $workers = 4,
        private readonly bool $debug = false,
    ) {
    }

    /**
     * 用 Workerman 承载应用。
     */
    public function serve(\Pboot\Application $app): void
    {
        if (!class_exists(\Workerman\Worker::class)) {
            throw new \RuntimeException(
                'WorkermanRunner 需要 Workerman（composer require workerman/workerman）'
            );
        }

        $worker = new \Workerman\Worker($this->listen);
        $worker->count = $this->workers;

        $worker->onMessage = function (object $connection, object $request) use ($app): void {
            try {
                $pbootRequest = Request::fromWorkerman($request);
                $pbootResponse = $app->handle($pbootRequest);
            } catch (\Throwable $e) {
                $pbootResponse = $this->debug
                    ? Response::json(['detail' => $e->getMessage(), 'exception' => $e::class], 500)
                    : Response::json(['detail' => 'Internal Server Error'], 500);
            } finally {
                $app->reset();
            }

            // Workerman 是可选依赖，用动态类名避免静态引用
            $responseClass = 'Workerman\\Protocols\\Http\\Response';
            $connection->send(new $responseClass(
                $pbootResponse->status,
                $pbootResponse->headers,
                $pbootResponse->body()
            ));
        };

        // 优雅停机：进程退出前清理请求级依赖
        $worker->onWorkerStop = function () use ($app): void {
            $app->reset();
        };

        \Workerman\Worker::runAll();
    }

    public function run(callable $handler): void
    {
        if (!class_exists(\Workerman\Worker::class)) {
            throw new \RuntimeException(
                'WorkermanRunner 需要 Workerman（composer require workerman/workerman）'
            );
        }

        $worker = new \Workerman\Worker($this->listen);
        $worker->count = $this->workers;
        $worker->onMessage = static function (object $connection, object $request) use ($handler): void {
            $pbootResponse = $handler(Request::fromWorkerman($request));
            // Workerman 是可选依赖，用动态类名避免静态引用
            $responseClass = 'Workerman\\Protocols\\Http\\Response';
            $connection->send(new $responseClass(
                $pbootResponse->status,
                $pbootResponse->headers,
                $pbootResponse->body()
            ));
        };
        \Workerman\Worker::runAll();
    }
}
