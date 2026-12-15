<?php

declare(strict_types=1);

namespace Hboot\Integration;

use Hboot\Middleware;
use Hboot\Request;
use Hboot\Response;

/**
 * 事务中间件。
 *
 * <p>每个请求开一个事务：正常返回就提交，抛异常就回滚。</p>
 *
 * <pre>{@code
 * $app->use(new TransactionMiddleware($db));
 * }</pre>
 */
final class TransactionMiddleware implements Middleware
{
    public function __construct(private readonly HbatisSession $database)
    {
    }

    public function handle(Request $request, callable $next): Response
    {
        $this->database->begin();

        try {
            $response = $next($request);
            // 5xx 说明处理过程出了问题，即便没抛异常也要回滚
            if ($response->status >= 500) {
                $this->database->rollback();
                return $response;
            }
            $this->database->commit();
            return $response;
        } catch (\Throwable $e) {
            $this->database->rollback();
            throw $e;
        }
    }
}
