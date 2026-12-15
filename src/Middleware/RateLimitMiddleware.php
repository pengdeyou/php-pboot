<?php

declare(strict_types=1);

namespace Hboot\Middleware;

use Hboot\Middleware;
use Hboot\Request;
use Hboot\Response;

/**
 * 限流中间件。
 *
 * <p>固定窗口计数（进程内内存）。默认按客户端 IP 限流，
 * 也可以按上下文里的键限流（例如登录后的用户 ID）。</p>
 *
 * <pre>{@code
 * $app->use(new RateLimitMiddleware(limit: 60, window: 60));          // 每 IP 每分钟 60 次
 * $app->use(new RateLimitMiddleware(limit: 1000, window: 3600, key: 'user_id'));
 * }</pre>
 *
 * <p><b>注意</b>：计数存在进程内存里，多 worker / 多机部署需要换成共享存储
 * （例如 Redis 的 INCR + EXPIRE）。</p>
 */
final class RateLimitMiddleware implements Middleware
{
    /** @var array<string, array{count: int, resetAt: int}> */
    private array $buckets = [];

    /**
     * @param int $limit 窗口内允许的请求数
     * @param int $window 窗口长度（秒）
     * @param string|null $key 计数键的来源：{@code ip} 用客户端 IP，
     *        其它字符串当作请求上下文里的键名
     * @param string $contextKey 限流信息写入上下文的键
     */
    public function __construct(
        private readonly int $limit = 60,
        private readonly int $window = 60,
        private readonly ?string $key = 'ip',
        private readonly string $contextKey = 'rate_limit',
        private readonly bool $enabled = true,
    ) {
    }

    public function handle(Request $request, callable $next): Response
    {
        if (!$this->enabled) {
            return $next($request);
        }

        $identity = $this->identity($request);
        $now = time();

        $bucket = $this->buckets[$identity] ?? null;
        if ($bucket === null || $bucket['resetAt'] <= $now) {
            $bucket = ['count' => 0, 'resetAt' => $now + $this->window];
        }

        $bucket['count']++;
        $this->buckets[$identity] = $bucket;

        $remaining = max(0, $this->limit - $bucket['count']);
        $resetAfter = max(0, $bucket['resetAt'] - $now);

        $request->context()->set($this->contextKey, [
            'limit' => $this->limit,
            'remaining' => $remaining,
            'reset' => $bucket['resetAt'],
        ]);

        if ($bucket['count'] > $this->limit) {
            $response = Response::json(['detail' => '请求过于频繁，请稍后再试'], 429);
            $response->headers['Retry-After'] = (string) $resetAfter;
            $response->headers['X-RateLimit-Limit'] = (string) $this->limit;
            $response->headers['X-RateLimit-Remaining'] = '0';
            $response->headers['X-RateLimit-Reset'] = (string) $bucket['resetAt'];
            return $response;
        }

        $response = $next($request);
        $response->headers['X-RateLimit-Limit'] = (string) $this->limit;
        $response->headers['X-RateLimit-Remaining'] = (string) $remaining;
        $response->headers['X-RateLimit-Reset'] = (string) $bucket['resetAt'];
        return $response;
    }

    /**
     * 限流身份标识。
     */
    private function identity(Request $request): string
    {
        if ($this->key === null || $this->key === 'ip') {
            return $request->header('X-Forwarded-For')
                ?? $request->header('X-Real-IP')
                ?? $request->header('Remote-Addr')
                ?? 'unknown';
        }

        $value = $request->context()->get($this->key);
        return is_scalar($value) ? (string) $value : 'unknown';
    }

    /** 清空计数（测试或热重载用）。 */
    public function reset(): void
    {
        $this->buckets = [];
    }
}
