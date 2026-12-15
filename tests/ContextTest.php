<?php

declare(strict_types=1);

namespace Pboot\Tests;

use Pboot\Application;
use Pboot\Attribute\Get;
use Pboot\Context;
use Pboot\Integration\PbatisSession;
use Pboot\Integration\TransactionMiddleware;
use Pboot\Middleware\RequestIdMiddleware;
use Pboot\Request;
use Pboot\Response;
use PHPUnit\Framework\TestCase;

/** 假的上帝对象，模拟 hbatis 的 Session。 */
class FakeSession
{
    public array $calls = [];
    public bool $inTransaction = false;

    public function begin(): void
    {
        $this->calls[] = 'begin';
        $this->inTransaction = true;
    }

    public function commit(): void
    {
        $this->calls[] = 'commit';
        $this->inTransaction = false;
    }

    public function rollback(): void
    {
        $this->calls[] = 'rollback';
        $this->inTransaction = false;
    }

    public function inTransaction(): bool
    {
        return $this->inTransaction;
    }

    public function close(): void
    {
        $this->calls[] = 'close';
    }
}

/** 会抛异常的控制器。 */
class FailingController
{
    #[Get('/fail')]
    public function fail(): array
    {
        throw new \RuntimeException('db error');
    }
}

/** 返回 500 响应的控制器。 */
class FiveHundredController
{
    #[Get('/five')]
    public function five(): Response
    {
        return Response::json(['detail' => 'internal'], 500);
    }
}

/** 正常控制器。 */
class OkController
{
    #[Get('/ok')]
    public function ok(): array
    {
        return ['ok' => true];
    }
}

class ContextTest extends TestCase
{
    // ---------- 请求上下文 ----------

    public function testContextStoresValues(): void
    {
        $context = new Context();
        $context->set('user_id', 42)->set('role', 'admin');

        $this->assertSame(42, $context->get('user_id'));
        $this->assertSame('admin', $context->get('role'));
        $this->assertTrue($context->has('user_id'));
        $this->assertFalse($context->has('nope'));
        $this->assertSame('def', $context->get('nope', 'def'));
    }

    public function testContextCanRemoveAndClear(): void
    {
        $context = new Context();
        $context->set('a', 1)->set('b', 2);
        $context->remove('a');
        $this->assertFalse($context->has('a'));
        $this->assertSame(['b' => 2], $context->all());

        $context->clear();
        $this->assertSame([], $context->all());
    }

    public function testEachRequestHasItsOwnContext(): void
    {
        $a = new Request('GET', '/a');
        $b = new Request('GET', '/b');
        $a->context()->set('x', 1);

        $this->assertNotSame($a->context(), $b->context());
        $this->assertNull($b->context()->get('x'));
    }

    public function testMiddlewareCanWriteIntoContextAndControllerReadsIt(): void
    {
        $app = new Application();
        $app->include(ContextController::class);
        $app->use(function (Request $request, callable $next): Response {
            $request->context()->set('user_id', 7);
            return $next($request);
        });

        $response = $app->handle(new Request('GET', '/whoami'));
        $this->assertSame('{"user_id":7}', $response->body());
    }

    public function testRequestIdMiddlewareSetsTraceId(): void
    {
        $app = new Application();
        $app->include(OkController::class);
        $app->use(new RequestIdMiddleware());

        $response = $app->handle(new Request('GET', '/ok'));
        $this->assertArrayHasKey('X-Request-Id', $response->headers);
        $this->assertSame(32, strlen($response->headers['X-Request-Id'])); // bin2hex(16 字节)
    }

    public function testRequestIdMiddlewareKeepsUpstreamId(): void
    {
        $app = new Application();
        $app->include(OkController::class);
        $app->use(new RequestIdMiddleware());

        $response = $app->handle(new Request('GET', '/ok', headers: ['X-Request-Id' => 'trace-123']));
        $this->assertSame('trace-123', $response->headers['X-Request-Id']);
    }

    // ---------- hbatis 集成 ----------

    public function testTransactionMiddlewareResolvesSessionPerRequest(): void
    {
        $resolved = 0;
        $sessions = [];

        $app = new Application();
        $app->include(OkController::class);
        $app->use(new TransactionMiddleware(function () use (&$resolved, &$sessions): PbatisSession {
            $resolved++;
            $session = new FakeSession();
            $sessions[] = $session;
            return new PbatisSession(static fn (): object => $session);
        }));

        $app->handle(new Request('GET', '/ok'));
        $app->handle(new Request('GET', '/ok'));

        $this->assertSame(2, $resolved, '每请求都重新解析会话');
        $this->assertCount(2, $sessions);
        foreach ($sessions as $session) {
            $this->assertSame(['begin', 'commit'], $session->calls, '每个会话各自提交一次');
        }
    }

    public function testTransactionMiddlewareCommitsOnSuccess(): void
    {
        $session = new FakeSession();
        $app = new Application();
        $app->include(OkController::class);
        $app->use(new TransactionMiddleware(new PbatisSession(static fn (): object => $session)));

        $response = $app->handle(new Request('GET', '/ok'));
        $this->assertSame(200, $response->status);
        $this->assertSame(['begin', 'commit'], $session->calls);
    }

    public function testTransactionMiddlewareRollsBackOnError(): void
    {
        $session = new FakeSession();
        $app = new Application();
        $app->include(FailingController::class);
        $app->use(new TransactionMiddleware(new PbatisSession(static fn (): object => $session)));

        // 意外异常一路向上抛，事务中间件已经回滚过了
        try {
            $app->handle(new Request('GET', '/fail'));
            $this->fail('应当抛出异常');
        } catch (\RuntimeException $e) {
            $this->assertSame('db error', $e->getMessage());
        }

        $this->assertSame(['begin', 'rollback'], $session->calls);
    }

    public function testTransactionMiddlewareRollsBackOn500Response(): void
    {
        $session = new FakeSession();
        $app = new Application();
        $app->include(FiveHundredController::class);
        $app->use(new TransactionMiddleware(new PbatisSession(static fn (): object => $session)));

        $response = $app->handle(new Request('GET', '/five'));
        $this->assertSame(500, $response->status);
        $this->assertSame(['begin', 'rollback'], $session->calls);
    }

    public function testSessionIsCreatedLazilyAndReused(): void
    {
        $created = 0;
        $provider = new PbatisSession(static function () use (&$created): object {
            $created++;
            return new FakeSession();
        });

        $this->assertSame(0, $created);
        $first = $provider->session();
        $second = $provider->session();
        $this->assertSame($first, $second);
        $this->assertSame(1, $created);
    }

    public function testHbatisProviderReportsMissingPackage(): void
    {
        if (class_exists('Hbatis\\Orm\\SessionFactory')) {
            $this->markTestSkipped('本机已安装 hbatis');
        }
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/hbatis/');
        PbatisSession::fromEngine(new \stdClass());
    }
}

/** 读取上下文的控制器。 */
class ContextController
{
    #[Get('/whoami')]
    public function whoami(Request $request): array
    {
        return ['user_id' => $request->context()->get('user_id')];
    }
}
