<?php

declare(strict_types=1);

namespace Pboot\Middleware;

use Pboot\Middleware;
use Pboot\Request;
use Pboot\Response;

/**
 * 跨域中间件。
 *
 * <p>对应 FastAPI 内置的 {@code CORSMiddleware}：补 CORS 响应头，
 * 并对预检请求（OPTIONS）直接短路返回。</p>
 */
final class CorsMiddleware implements Middleware
{
    /**
     * @param string[] $allowOrigins 允许的来源，{@code *} 表示全部
     * @param string[] $allowMethods 允许的方法
     * @param string[] $allowHeaders 允许的请求头
     * @param string[] $exposeHeaders 暴露给浏览器的响应头
     * @param int $maxAge 预检结果缓存秒数
     */
    public function __construct(
        private readonly array $allowOrigins = ['*'],
        private readonly array $allowMethods = ['GET', 'POST', 'PUT', 'DELETE', 'OPTIONS'],
        private readonly array $allowHeaders = ['*'],
        private readonly array $exposeHeaders = [],
        private readonly int $maxAge = 600,
        private readonly bool $allowCredentials = false,
    ) {
    }

    public function handle(Request $request, callable $next): Response
    {
        $origin = $request->header('Origin');
        $response = $request->method === 'OPTIONS'
            ? new Response('', 204)
            : $next($request);

        if ($origin !== null) {
            $allowed = in_array('*', $this->allowOrigins, true)
                ? ($this->allowCredentials ? $origin : '*')
                : (in_array($origin, $this->allowOrigins, true) ? $origin : null);

            if ($allowed !== null) {
                $response->headers['Access-Control-Allow-Origin'] = $allowed;
                $response->headers['Access-Control-Allow-Methods'] = implode(', ', $this->allowMethods);
                $response->headers['Access-Control-Allow-Headers'] = implode(', ', $this->allowHeaders);
                $response->headers['Access-Control-Max-Age'] = (string) $this->maxAge;
                if ($this->allowCredentials) {
                    $response->headers['Access-Control-Allow-Credentials'] = 'true';
                }
                if ($this->exposeHeaders !== []) {
                    $response->headers['Access-Control-Expose-Headers'] = implode(', ', $this->exposeHeaders);
                }
            }
        }

        return $response;
    }
}
