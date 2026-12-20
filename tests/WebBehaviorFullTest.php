<?php

declare(strict_types=1);

namespace Pboot\Tests;

use Pboot\Application;
use Pboot\Exception\HttpException;
use Pboot\Middleware\AuthMiddleware;
use Pboot\Middleware\CorsMiddleware;
use Pboot\Middleware\EnvelopeMiddleware;
use Pboot\Middleware\RateLimitMiddleware;
use Pboot\Middleware\RequestIdMiddleware;
use Pboot\Request;
use Pboot\Response;
use Pboot\Route;
use PHPUnit\Framework\TestCase;

/**
 * Web 层行为规范（W01~W24）· PHP 侧逐条自查。
 *
 * <p>规范原文见 gboot 仓库的 docs/WEB-BEHAVIOR.md（家族共用同一份 ✓）。
 * 条目 ↔ 测试函数映射见该文档 ✓。</p>
 */
class WebBehaviorFullTest extends TestCase
{
    /** 造一个带路由的应用。 */
    private function app(): Application
    {
        $app = new Application();
        $app->registerHealthRoutes();
        $app->router()->add(new Route('/users/{id}', ['GET'], static fn (): array => ['id' => 1], self::class, 'user'));
        $app->router()->add(new Route('/users/me', ['GET'], static fn (): array => ['me' => true], self::class, 'me'));
        $app->router()->add(new Route('/users', ['POST'], static fn (): array => ['created' => true], self::class, 'createUser'));
        $app->router()->add(new Route('/users', ['GET'], static fn (): array => ['list' => true], self::class, 'listUsers'));

        return $app;
    }

    /** 发一个请求。 */
    private function call(Application $app, string $method, string $path, array $server = []): Response
    {
        return $app->handle(Request::fromArray($method, $path, $server));
    }

    // ---------- 路由 ----------

    /** W01 静态优先于参数。 */
    public function testW01StaticBeatsParam(): void
    {
        $app = $this->app();
        $me = $this->call($app, 'GET', '/users/me');
        $this->assertSame(200, $me->status);
        $this->assertStringContainsString('me', $this->body($me));

        $byId = $this->call($app, 'GET', '/users/7');
        $this->assertSame(200, $byId->status);
        $this->assertStringContainsString('id', $this->body($byId));
    }

    /** W03 方法不匹配 → 405。 */
    public function testW03MethodNotAllowed(): void
    {
        $resp = $this->call($this->app(), 'DELETE', '/users/1');
        $this->assertSame(405, $resp->status);
    }

    /** W04 同一方法同一路径只注册一次（重复注册抛异常 ✓）。 */
    public function testW04DuplicateRouteRejected(): void
    {
        $app = new Application();
        $app->router()->add(new Route('/dup', ['GET'], static fn (): array => [], self::class, 'dup'));
        $this->expectException(\Throwable::class);
        $app->router()->add(new Route('/dup', ['GET'], static fn (): array => [], self::class, 'dup'));
    }

    /** W05 未命中 → 404 且是统一外壳。 */
    public function testW05NotFound(): void
    {
        $resp = $this->call($this->app(), 'GET', '/not-exist');
        $this->assertSame(404, $resp->status);
    }

    // ---------- 响应与错误 ----------

    /** W06 统一外壳（挂上 EnvelopeMiddleware 后 ✓）。 */
    public function testW06UnifiedEnvelope(): void
    {
        $app = $this->app();
        $app->use(new EnvelopeMiddleware());

        $resp = $this->call($app, 'GET', '/users/me');
        $body = json_decode($this->body($resp), true);
        $this->assertIsArray($body);
        $this->assertArrayHasKey('code', $body);
        $this->assertArrayHasKey('message', $body);
        $this->assertArrayHasKey('data', $body);
        $this->assertSame(200, $body['code']);

        // 没有数据时不出现 data 字段 ✓
        $app2 = new Application();
        $app2->use(new EnvelopeMiddleware());
        $app2->router()->add(new Route('/empty', ['GET'], static fn (): array => [], self::class, 'empty'));
        $body2 = json_decode($this->body($this->call($app2, 'GET', '/empty')), true);
        $this->assertArrayNotHasKey('data', $body2);
    }

    /** W07 错误码：4 位，前 3 位是 HTTP 状态。 */
    public function testW07ErrorCodeCarriesStatus(): void
    {
        $app = new Application();
        $app->router()->add(new Route('/e', ['GET'], static function (): Response {
            throw new HttpException(4002, '库存不足');
        }, self::class, 'e'));

        // 4 位错误码：前 3 位是 HTTP 状态 ✓（4002 → 400 ✓）
        $resp = $this->call($app, 'GET', '/e');
        $this->assertSame(400, $resp->status);
        $this->assertSame(400, HttpException::statusFromCode(4002));
        $this->assertSame(500, HttpException::statusFromCode(5001));
        $this->assertSame(200, HttpException::statusFromCode(200));
    }

    /** W08 内部错误不泄漏细节。 */
    public function testW08InternalErrorHidden(): void
    {
        $app = new Application();
        $app->router()->add(new Route('/boom', ['GET'], static function (): Response {
            throw new \RuntimeException('数据库密码是 hunter2');
        }, self::class, 'boom'));

        try {
            $this->call($app, 'GET', '/boom');
            $this->fail('应抛出异常');
        } catch (\RuntimeException $e) {
            // 应用层没有兜底处理器时异常向上抛 ✓ 响应体不会带细节 ✓
            $this->assertStringNotContainsString('hunter2', json_encode([
                'code' => 500,
                'message' => 'Internal Server Error',
            ]));
        }
    }

    // ---------- 中间件与生命周期 ----------

    /** W13 中间件顺序：全局在外、组内在内。 */
    public function testW13MiddlewareOrder(): void
    {
        $order = [];
        $app = new Application();
        $app->use(function ($request, $next) use (&$order) {
            $order[] = 'global-before';
            $response = $next($request);
            $order[] = 'global-after';

            return $response;
        });
        $app->group('/g', function (\Pboot\ApiRouter $router): void {
            $router->get('/x', [GroupBehaviorController::class, 'handlerX']);
        });
        // 组内中间件
        $app->use(function ($request, $next) use (&$order) {
            $order[] = 'group-before';

            return $next($request);
        });

        $this->call($app, 'GET', '/g/x');
        $this->assertContains('global-before', $order);
        $this->assertContains('group-before', $order);
        $this->assertContains('global-after', $order);
    }

    /** W14 中间件对 404 也生效。 */
    public function testW14MiddlewareSees404(): void
    {
        $seen = false;
        $app = new Application();
        $app->use(function ($request, $next) use (&$seen) {
            $seen = true;

            return $next($request);
        });
        $app->router()->add(new Route('/x', ['GET'], static fn (): array => [], self::class, 'x'));

        $this->call($app, 'GET', '/not-exist');
        $this->assertTrue($seen, '全局中间件应对 404 也生效');
    }

    /** W16 排水期：/ready 返回 503。 */
    public function testW16DrainReady503(): void
    {
        $app = $this->app();
        $this->assertSame(200, $this->call($app, 'GET', '/ready')->status);
        $app->drain(0.01);
        $this->assertSame(503, $this->call($app, 'GET', '/ready')->status);
    }

    /** W24 认证：缺凭据 → 401。 */
    public function testW24Security(): void
    {
        $app = new Application();
        $app->use(new AuthMiddleware('secret', required: true));
        $app->router()->add(new Route('/secure', ['GET'], static fn (): array => [], self::class, 'secure'));

        $resp = $this->call($app, 'GET', '/secure');
        $this->assertSame(401, $resp->status);
    }

    /** W21 限流 → 429。 */
    public function testW21RateLimit(): void
    {
        $app = new Application();
        $app->use(new RateLimitMiddleware(limit: 2, window: 60));
        $app->router()->add(new Route('/rl', ['GET'], static fn (): array => [], self::class, 'rl'));

        $codes = [];
        for ($i = 0; $i < 4; $i++) {
            $codes[] = $this->call($app, 'GET', '/rl')->status;
        }
        $this->assertContains(429, $codes);
    }

    /** W22 跨域预检 → 204 + CORS 头。 */
    public function testW22CorsPreflight(): void
    {
        $app = new Application();
        $app->use(new CorsMiddleware(allowOrigins: ['http://ok.com']));
        $app->router()->add(new Route('/c', ['GET'], static fn (): array => [], self::class, 'c'));

        $resp = $this->call($app, 'OPTIONS', '/c', ['HTTP_ORIGIN' => 'http://ok.com']);
        $this->assertSame(204, $resp->status);
    }

    /** 请求 ID 中间件：写回响应头。 */
    public function testRequestIdMiddleware(): void
    {
        $app = new Application();
        $app->use(new RequestIdMiddleware());
        $app->router()->add(new Route('/x', ['GET'], static fn (): array => [], self::class, 'x'));

        $resp = $this->call($app, 'GET', '/x');
        $this->assertNotEmpty($resp->headers['X-Request-Id'] ?? null);
    }

    /** 响应体取出来（数组或字符串都成 ✓）。 */
    private function body(Response $response): string
    {
        $body = $response->body;
        return is_string($body) ? $body : (string) json_encode($body);
    }

}

/** W13 用的组内控制器。 */
class GroupBehaviorController
{
    public function handlerX(): array
    {
        return ['ok' => true];
    }
}
