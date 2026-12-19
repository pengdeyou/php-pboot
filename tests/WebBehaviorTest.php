<?php

declare(strict_types=1);

namespace Pboot\Tests;

use Pboot\Application;
use Pboot\Exception\HttpException;
use Pboot\Middleware\AuthMiddleware;
use Pboot\Middleware\RateLimitMiddleware;
use Pboot\Request;
use Pboot\Route;
use PHPUnit\Framework\TestCase;

/**
 * Web 层行为规范（W01~W24）· PHP 侧自查。
 *
 * 规范原文见 gboot 仓库的 docs/WEB-BEHAVIOR.md（家族共用同一份 ✓）。
 * 本文件只断言**本语言已实现**的条目 ✓；差异记在 README ✓。
 */
class WebBehaviorTest extends TestCase
{
    /** 造一个带路由的应用。 */
    private function app(): Application
    {
        $app = new Application();
        $app->registerHealthRoutes();
        $app->router()->add(new Route(
            '/users/{id}',
            ['GET'],
            static fn (): array => ['id' => 1],
            self::class,
            'user'
        ));
        $app->router()->add(new Route(
            '/users',
            ['POST'],
            static fn (): array => ['created' => true],
            self::class,
            'createUser'
        ));

        return $app;
    }

    /** 发一个请求。 */
    private function call(Application $app, string $method, string $path, array $server = [])
    {
        return $app->handle(Request::fromArray($method, $path, $server));
    }

    // W03 方法不匹配 → 405（异常被应用的异常处理器转成响应 ✓）
    public function testMethodNotAllowed(): void
    {
        $resp = $this->call($this->app(), 'DELETE', '/users/1');
        $this->assertSame(405, $resp->status);
    }

    // W06 / W16 内置健康路由
    public function testHealthEndpoints(): void
    {
        $app = $this->app();
        $this->assertSame(200, $this->call($app, 'GET', '/health')->status);
        $this->assertSame(200, $this->call($app, 'GET', '/ready')->status);
    }

    // W16 排水期：/ready 返回 503，/health 不受影响
    public function testDrainReadyReturns503(): void
    {
        $app = $this->app();
        $app->drain(0.01);
        $this->assertTrue($app->isDraining());
        $this->assertSame(503, $this->call($app, 'GET', '/ready')->status);
        $this->assertSame(200, $this->call($app, 'GET', '/health')->status);
    }

    // W21 限流 → 429
    public function testRateLimit(): void
    {
        $app = new Application();
        $app->use(new RateLimitMiddleware(limit: 2, window: 60));
        $app->router()->add(new Route(
            '/rl',
            ['GET'],
            static fn (): array => ['ok' => true],
            self::class,
            'rl'
        ));

        $codes = [];
        for ($i = 0; $i < 4; $i++) {
            $codes[] = $this->call($app, 'GET', '/rl')->status;
        }
        $this->assertContains(429, $codes, '超过速率应被限流');
    }

    // W24 认证：缺凭据 → 401
    public function testAuthRequired(): void
    {
        $app = new Application();
        $app->use(new AuthMiddleware('secret', required: true));
        $app->router()->add(new Route(
            '/secure',
            ['GET'],
            static fn (): array => ['ok' => true],
            self::class,
            'secure'
        ));

        $resp = $this->call($app, 'GET', '/secure');
        $this->assertSame(401, $resp->status, '缺少凭据应被拒绝');
    }

    // W01 / W02 路径参数
    public function testPathParam(): void
    {
        $app = $this->app();
        $resp = $this->call($app, 'GET', '/users/42');
        $this->assertSame(200, $resp->status);
    }
}
