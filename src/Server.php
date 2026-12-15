<?php

declare(strict_types=1);

namespace Pboot;

/**
 * 服务器前置控制器。
 *
 * <p>把「取请求 → 分发 → 写响应」串成一次完整的 HTTP 处理，
 * 可直接挂到 PHP 内置服务器或任意 SAPI 上：</p>
 *
 * <pre>{@code
 * $app = new Application();
 * $app->include(ItemController::class);
 * (new Server($app))->run();
 * }</pre>
 */
final class Server
{
    private ResponseEmitter $emitter;

    public function __construct(
        private readonly Application $app,
        ?ResponseEmitter $emitter = null,
        ?bool $debug = null,
    ) {
        $this->emitter = $emitter ?? new ResponseEmitter();
        // debug 归应用所有（默认异常处理器的细节输出由它决定）
        if ($debug !== null) {
            $app->debug($debug);
        }
    }

    /**
     * 处理一次请求并写出响应。
     *
     * <p>未捕获的异常兜成 500；{@code debug=true} 时带上异常细节。</p>
     */
    public function run(?Request $request = null): void
    {
        $method = 'GET';
        try {
            $request ??= Request::fromGlobals();
            $method = $request->method;
            $response = $this->app->handle($request);
        } catch (\Throwable $e) {
            // 请求构造阶段出错（如非法 JSON 400）——交给应用的异常处理器
            $fallback = new Request('GET', '/');
            $response = $this->app->isDebug()
                ? Response::json(['detail' => $e->getMessage(), 'exception' => $e::class], 500)
                : $this->safeHandleException($e, $fallback);
        }
        $this->emitter->emit($response, $method);
    }

    /**
     * 用应用的异常处理器转换异常；没有处理器时兜成 500。
     */
    private function safeHandleException(\Throwable $e, Request $request): Response
    {
        try {
            return $this->app->handleException($e, $request);
        } catch (\Throwable) {
            return Response::json(['detail' => 'Internal Server Error'], 500);
        }
    }

    /**
     * 处理一次请求并返回响应（不写出）。
     */
    public function handle(?Request $request = null): Response
    {
        $request ??= Request::fromGlobals();

        try {
            return $this->app->handle($request);
        } catch (\Throwable $e) {
            return $this->app->isDebug()
                ? Response::json([
                    'detail' => $e->getMessage(),
                    'exception' => $e::class,
                    'file' => $e->getFile() . ':' . $e->getLine(),
                    'trace' => array_slice(explode("\n", $e->getTraceAsString()), 0, 8),
                ], 500)
                : Response::json(['detail' => 'Internal Server Error'], 500);
        }
    }

    /** 响应写出器。 */
    public function emitter(): ResponseEmitter
    {
        return $this->emitter;
    }
}
