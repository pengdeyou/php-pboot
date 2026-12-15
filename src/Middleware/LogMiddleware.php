<?php

declare(strict_types=1);

namespace Pboot\Middleware;

use Pboot\Exception\HttpException;
use Pboot\Exception\ValidationException;
use Pboot\Log\Logger;
use Pboot\Middleware;
use Pboot\Request;
use Pboot\Response;

/**
 * 访问日志中间件。
 *
 * <p>每个请求记录一条结构化日志：方法、路径、状态码、耗时、请求 ID、
 * 客户端 IP 与用户代理。</p>
 *
 * <pre>{@code
 * $app->use(new LogMiddleware(new Logger(level: 'info')));
 * }</pre>
 */
final class LogMiddleware implements Middleware
{
    public function __construct(
        private readonly Logger $logger,
        private readonly string $requestIdKey = 'request_id',
        private readonly bool $logRequestBody = false,
    ) {
    }

    public function handle(Request $request, callable $next): Response
    {
        $start = microtime(true);

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            // 异常在最外层才被转成响应，中间件这里看到的是异常本身，
            // 因此从异常推断状态码（HttpException 自带 statusCode）
            $status = self::statusOf($e);
            $context = $this->context($request, $status, microtime(true) - $start) + [
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ];

            if ($status >= 500) {
                $this->logger->error('请求处理异常', $context);
            } elseif ($status >= 400) {
                $this->logger->warning('请求异常', $context);
            } else {
                $this->logger->info('请求完成', $context);
            }
            throw $e;
        }

        $duration = microtime(true) - $start;
        $context = $this->context($request, $response->status, $duration);

        if ($response->status >= 500) {
            $this->logger->error('请求失败', $context);
        } elseif ($response->status >= 400) {
            $this->logger->warning('请求异常', $context);
        } else {
            $this->logger->info('请求完成', $context);
        }

        return $response;
    }

    /**
     * 从异常推断 HTTP 状态码。
     */
    private static function statusOf(\Throwable $e): int
    {
        if ($e instanceof HttpException) {
            return $e->statusCode;
        }
        if ($e instanceof ValidationException) {
            return 422;
        }
        return 500;
    }

    /**
     * 日志上下文。
     *
     * @return array<string, mixed>
     */
    private function context(Request $request, int $status, float $duration): array
    {
        $context = [
            'method' => $request->method,
            'path' => $request->path,
            'status' => $status,
            'duration_ms' => round($duration * 1000, 2),
            'ip' => $request->header('X-Forwarded-For')
                ?? $request->header('X-Real-IP')
                ?? $request->header('Remote-Addr'),
            'user_agent' => $request->header('User-Agent'),
        ];

        $requestId = $request->context()->get($this->requestIdKey);
        if ($requestId !== null) {
            $context['request_id'] = $requestId;
        }

        if ($this->logRequestBody && $request->body !== []) {
            $context['body'] = $request->body;
        }

        return $context;
    }
}
