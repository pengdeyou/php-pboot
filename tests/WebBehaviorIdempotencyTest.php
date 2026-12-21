<?php

declare(strict_types=1);

namespace Pboot\Tests;

use Pboot\Application;
use Pboot\Middleware\IdempotencyMiddleware;
use Pboot\Request;
use Pboot\Response;
use Pboot\Route;
use PHPUnit\Framework\TestCase;

/**
 * Web 层行为规范 W25（幂等键）· PHP 侧逐条自查。
 *
 * <p>规范原文见 gboot 仓库的 docs/WEB-BEHAVIOR.md（家族共用同一份 ✓）。</p>
 */
class WebBehaviorIdempotencyTest extends TestCase
{
    /** @var int 处理器被调用的次数。 */
    private int $executed = 0;

    /** 造一个带幂等中间件的应用。 */
    private function app(int $ttl = 86400): Application
    {
        $app = new Application();
        $app->use(new IdempotencyMiddleware(ttl: $ttl));
        $app->router()->add(new Route(
            '/order',
            ['POST'],
            function (): array {
                $this->executed++;
                return ['order_id' => 1001];
            },
            self::class,
            'order',
        ));
        $app->router()->add(new Route(
            '/other',
            ['POST'],
            function (): array {
                $this->executed++;
                return ['other' => true];
            },
            self::class,
            'other',
        ));
        $app->router()->add(new Route(
            '/fail',
            ['POST'],
            function (): Response {
                $this->executed++;
                return Response::json(['err' => 'boom'], 500);
            },
            self::class,
            'fail',
        ));
        $app->router()->add(new Route(
            '/list',
            ['GET'],
            function (): array {
                $this->executed++;
                return ['list' => true];
            },
            self::class,
            'list',
        ));
        return $app;
    }

    /** 发一个请求。 */
    private function call(Application $app, string $method, string $path, array $server = []): Response
    {
        return $app->handle(Request::fromArray($method, $path, $server));
    }

    /** W25 幂等键：同键只执行一次 ✓ 回放带标记 ✓。 */
    public function testW25IdempotencyReplay(): void
    {
        $app = $this->app();

        $first = $this->call($app, 'POST', '/order', ['HTTP_IDEMPOTENCY_KEY' => 'k1']);
        $this->assertSame(200, $first->status);
        $this->assertArrayNotHasKey('Idempotency-Replayed', $first->headers);

        $second = $this->call($app, 'POST', '/order', ['HTTP_IDEMPOTENCY_KEY' => 'k1']);
        $this->assertSame($first->status, $second->status);
        $this->assertSame($first->body(), $second->body());
        $this->assertSame('true', $second->headers['Idempotency-Replayed'] ?? null);
        $this->assertSame(1, $this->executed, '同键重复请求处理器只应执行一次');
    }

    /** W25 细则 1：作用域按 (方法, 路径, 键) 隔离 ✓。 */
    public function testW25IdempotencyScopeIsolation(): void
    {
        $app = $this->app();

        $this->call($app, 'POST', '/order', ['HTTP_IDEMPOTENCY_KEY' => 'k1']);
        $other = $this->call($app, 'POST', '/other', ['HTTP_IDEMPOTENCY_KEY' => 'k1']);
        $this->assertSame(200, $other->status);
        $this->assertArrayNotHasKey('Idempotency-Replayed', $other->headers);
        $this->assertSame(2, $this->executed, '不同路径应各执行一次');
    }

    /** W25 细则 2：GET 天然幂等 → 忽略幂等键 ✓。 */
    public function testW25IdempotencyIgnoresGet(): void
    {
        $app = $this->app();
        for ($i = 0; $i < 3; $i++) {
            $resp = $this->call($app, 'GET', '/list', ['HTTP_IDEMPOTENCY_KEY' => 'same']);
            $this->assertArrayNotHasKey('Idempotency-Replayed', $resp->headers);
        }
        $this->assertSame(3, $this->executed, 'GET 不该被幂等缓存');
    }

    /** W25 细则 5：失败（5xx）不缓存 ✓ 同键重试能真正重跑 ✓。 */
    public function testW25IdempotencyFailureNotCached(): void
    {
        $app = $this->app();

        $first = $this->call($app, 'POST', '/fail', ['HTTP_IDEMPOTENCY_KEY' => 'f1']);
        $this->assertSame(500, $first->status);

        $retry = $this->call($app, 'POST', '/fail', ['HTTP_IDEMPOTENCY_KEY' => 'f1']);
        $this->assertSame(500, $retry->status);
        $this->assertArrayNotHasKey('Idempotency-Replayed', $retry->headers);
        $this->assertSame(2, $this->executed, '失败后应允许重跑');
    }

    /** W25 细则 7/8：无键放行 ✓ 空白键视为没带 ✓。 */
    public function testW25IdempotencyNoKey(): void
    {
        $app = $this->app();

        $noKey = $this->call($app, 'POST', '/order');
        $this->assertSame(200, $noKey->status);
        $this->assertArrayNotHasKey('Idempotency-Replayed', $noKey->headers);

        $blank = $this->call($app, 'POST', '/order', ['HTTP_IDEMPOTENCY_KEY' => '   ']);
        $this->assertSame(200, $blank->status);
        $this->assertArrayNotHasKey('Idempotency-Replayed', $blank->headers);
        $this->assertSame(2, $this->executed);
    }
}
