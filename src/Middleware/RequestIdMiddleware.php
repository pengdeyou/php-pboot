<?php

declare(strict_types=1);

namespace Pboot\Middleware;

use Pboot\Middleware;
use Pboot\Request;
use Pboot\Response;

/**
 * 追踪 ID 中间件。
 *
 * <p>给每个请求分配（或沿用上游传来的）追踪 ID，写进请求上下文并回写到响应头，
 * 便于全链路排查。</p>
 */
final class RequestIdMiddleware implements Middleware
{
    public function __construct(
        private readonly string $header = 'X-Request-Id',
        private readonly string $contextKey = 'request_id',
    ) {
    }

    public function handle(Request $request, callable $next): Response
    {
        $requestId = $request->header($this->header);
        if ($requestId === null || $requestId === '') {
            $requestId = bin2hex(random_bytes(16));
        }

        $request->context()->set($this->contextKey, $requestId);

        $response = $next($request);
        $response->headers[$this->header] = $requestId;
        return $response;
    }
}
