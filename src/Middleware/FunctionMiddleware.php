<?php

declare(strict_types=1);

namespace Hboot\Middleware;

use Hboot\Middleware;
use Hboot\Request;
use Hboot\Response;

/**
 * 闭包中间件。
 *
 * <p>把普通闭包适配成 {@see Middleware}，用于快速书写而不必定义类：</p>
 *
 * <pre>{@code
 * $app->use(fn (Request $request, callable $next): Response => $next($request));
 * }</pre>
 */
final class FunctionMiddleware implements Middleware
{
    /** @var callable(Request, callable): Response */
    private \Closure $handler;

    public function __construct(callable $handler)
    {
        $this->handler = \Closure::fromCallable($handler);
    }

    public function handle(Request $request, callable $next): Response
    {
        return ($this->handler)($request, $next);
    }
}
