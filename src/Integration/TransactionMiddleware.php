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
 *
 * // 常驻进程 / 请求级会话：传解析器，每请求从容器取当前会话
 * $app->use(new TransactionMiddleware(fn () => $container->get(HbatisSession::class)));
 * }</pre>
 */
final class TransactionMiddleware implements Middleware
{
    /** @param HbatisSession|(\Closure(): HbatisSession) $database 会话或请求级解析器 */
    public function __construct(private readonly HbatisSession|\Closure $database)
    {
    }

    public function handle(Request $request, callable $next): Response
    {
        $database = $this->database instanceof \Closure
            ? ($this->database)()
            : $this->database;

        $database->begin();

        try {
            $response = $next($request);
            // 5xx 说明处理过程出了问题，即便没抛异常也要回滚
            if ($response->status >= 500) {
                $database->rollback();
                return $response;
            }
            $database->commit();
            return $response;
        } catch (\Throwable $e) {
            $database->rollback();
            throw $e;
        }
    }
}
