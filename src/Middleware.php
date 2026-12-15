<?php

declare(strict_types=1);

namespace Hboot;

/**
 * 中间件。
 *
 * <p>对应 Starlette / FastAPI 的 {@code @app.middleware("http")}：
 * 在请求到达路由之前、响应返回之后各插一道钩子。</p>
 *
 * <pre>{@code
 * final class TimingMiddleware implements Middleware {
 *     public function handle(Request $request, callable $next): Response {
 *         $start = microtime(true);
 *         $response = $next($request);
 *         $response->headers['X-Time'] = (string) (microtime(true) - $start);
 *         return $response;
 *     }
 * }
 * }</pre>
 */
interface Middleware
{
    /**
     * 处理请求。
     *
     * @param callable(Request): Response $next 下一个中间件或路由处理器
     */
    public function handle(Request $request, callable $next): Response;
}
