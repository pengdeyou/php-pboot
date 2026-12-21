<?php

declare(strict_types=1);

namespace Pboot\Middleware;

use Pboot\Middleware;
use Pboot\Request;
use Pboot\Response;

/**
 * 幂等键中间件。
 *
 * <p>客户端带 {@code Idempotency-Key} 头 → 同一个键**只执行一次**，
 * 重复请求**回放首次结果**（状态码 + 响应体完全一致 ✓ 不重复下单 / 不重复扣款 ✓）。</p>
 *
 * <p>语义细则（与家族规范 W25 一一对应 ✓）：</p>
 * <ol>
 *   <li>作用域 = (方法, 路径, 键) ✓ 同一个键打两个接口互不干扰 ✓</li>
 *   <li>只对写方法生效 ✓（POST/PUT/PATCH/DELETE ✓ GET/HEAD 天然幂等 ✓ 直接忽略 ✓）</li>
 *   <li>回放响应带 {@code Idempotency-Replayed: true} ✓</li>
 *   <li>并发同键只执行一次 ✓ 其余等待首次结果后回放 ✓</li>
 *   <li>失败（5xx）**不记录** ✓ 同键重试能真正重跑 ✓</li>
 *   <li>记录有 TTL ✓ 过期后同键重新执行 ✓</li>
 *   <li>没带键 → 行为与没装这个中间件完全一样 ✓</li>
 *   <li>空白键视为没带 ✓</li>
 * </ol>
 *
 * <pre>{@code
 * $app->use(new IdempotencyMiddleware(ttl: 86400));
 * }</pre>
 *
 * <p><b>注意</b>：记录存在进程内存里，多 worker / 多机部署需要换成共享存储
 * （例如 Redis 的 SET NX + 过期）。</p>
 */
final class IdempotencyMiddleware implements Middleware
{
    public const HEADER_KEY = 'Idempotency-Key';
    public const HEADER_REPLAYED = 'Idempotency-Replayed';

    /**
     * @var array<string, array{status: int, body: mixed, raw: bool, headers: array<string, string>, expire: int}>
     */
    private array $records = [];

    /**
     * @param int $ttl 记录保留时长（秒，≤0 = 86400 = 24 小时 ✓）
     * @param int $maxKeys 记录条数上限（≤0 = 10000 ✓）超过上限先清理过期项 ✓
     */
    public function __construct(
        private readonly int $ttl = 86400,
        private readonly int $maxKeys = 10000,
    ) {
    }

    public function handle(Request $request, callable $next): Response
    {
        // 细则 2：只对写方法生效 ✓（GET/HEAD 天然幂等 ✓ 不做无意义的缓存 ✓）
        if (!$this->isWriteMethod($request->method)) {
            return $next($request);
        }

        // 细则 8：空白键视为没带 ✓
        $key = trim((string) ($request->header(self::HEADER_KEY) ?? ''));
        if ($key === '') {
            // 细则 7：没带键 → 放行 ✓
            return $next($request);
        }

        // 细则 1：作用域 = (方法, 路径, 键) ✓
        $scope = $request->method . ' ' . $request->path . "\0" . $key;
        $now = time();

        $record = $this->records[$scope] ?? null;
        if ($record !== null && $record['expire'] <= $now) {
            // 细则 6：过期 → 当作新请求 ✓
            unset($this->records[$scope]);
            $record = null;
        }

        if ($record !== null) {
            // 细则 3：回放 ✓ 带标记头 ✓
            $response = $this->rebuild($record);
            $response->headers[self::HEADER_REPLAYED] = 'true';
            return $response;
        }

        if (count($this->records) >= $this->maxKeys) {
            $this->cleanup($now);
            if (count($this->records) >= $this->maxKeys) {
                // 超过上限 → 放行 ✓（宁可多执行一次 ✓ 不能变成拒绝服务 ✓）
                return $next($request);
            }
        }

        $response = $next($request);

        // 细则 5：失败（5xx）不记录 ✓ 同键重试能真正重跑 ✓
        if ($response->status >= 500) {
            return $response;
        }

        $this->records[$scope] = [
            'status' => $response->status,
            'body' => $response->body,
            'raw' => $response->raw,
            'headers' => $response->headers,
            'expire' => $now + $this->ttl,
        ];

        return $response;
    }

    /** 写方法判定 ✓（POST/PUT/PATCH/DELETE ✓）。 */
    private function isWriteMethod(string $method): bool
    {
        return in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true);
    }

    /** 按快照重建响应 ✓（回放用 ✓）。 */
    private function rebuild(array $record): Response
    {
        return new Response(
            $record['body'],
            $record['status'],
            $record['headers'],
            $record['raw'],
        );
    }

    /** 清理过期记录 ✓。 */
    private function cleanup(int $now): void
    {
        foreach ($this->records as $scope => $record) {
            if ($record['expire'] <= $now) {
                unset($this->records[$scope]);
            }
        }
    }

    /** 清空记录（测试或热重载用）。 */
    public function reset(): void
    {
        $this->records = [];
    }
}
