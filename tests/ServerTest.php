<?php

declare(strict_types=1);

namespace Pboot\Tests;

use Pboot\Application;
use Pboot\Attribute\Get;
use Pboot\Container;
use Pboot\Request;
use Pboot\Response;
use Pboot\ResponseEmitter;
use Pboot\Server;
use Pboot\Server\PhpServerRunner;
use Pboot\Server\SwooleRunner;
use Pboot\Server\WorkermanRunner;
use PHPUnit\Framework\TestCase;

/** 简单控制器。 */
class HelloController
{
    #[Get('/hello')]
    public function hello(): array
    {
        return ['hello' => 'world'];
    }
}

/** 会抛异常的控制器。 */
class ExplodeController
{
    #[Get('/explode')]
    public function explode(): array
    {
        throw new \RuntimeException('boom');
    }
}

class ServerTest extends TestCase
{
    private function app(): Application
    {
        $app = new Application();
        $app->include(HelloController::class);
        return $app;
    }

    // ---------- 响应写出 ----------

    public function testRawMessageContainsStatusHeadersAndBody(): void
    {
        $emitter = new ResponseEmitter();
        $response = Response::json(['ok' => true]);
        $response->headers['X-Test'] = 'yes';

        $raw = $emitter->toRawMessage($response);
        $this->assertStringStartsWith("HTTP/1.1 200 OK\r\n", $raw);
        $this->assertStringContainsString("X-Test: yes\r\n", $raw);
        $this->assertStringContainsString("Content-Type: application/json\r\n", $raw);
        $this->assertStringEndsWith('{"ok":true}', $raw);
    }

    public function testStatusCodePhraseIsRendered(): void
    {
        $emitter = new ResponseEmitter();
        $this->assertStringStartsWith(
            'HTTP/1.1 404 Not Found',
            $emitter->toRawMessage(Response::json(['d' => 1], 404))
        );
    }

    public function testNoContentStatusHasNoBody(): void
    {
        $emitter = new ResponseEmitter();
        $raw = $emitter->toRawMessage(new Response(null, 204));
        $this->assertStringStartsWith('HTTP/1.1 204 No Content', $raw);
        $this->assertStringEndsWith("\r\n\r\n", $raw);
    }

    public function testUnprocessableEntityHasProperReasonPhrase(): void
    {
        $emitter = new ResponseEmitter();
        $this->assertStringStartsWith(
            'HTTP/1.1 422 Unprocessable Entity',
            $emitter->toRawMessage(Response::json(['detail' => []], 422))
        );
    }

    public function testHeadRequestHasHeadersButNoBody(): void
    {
        $emitter = new ResponseEmitter();
        $raw = $emitter->toRawMessage(Response::json(['ok' => true]), 'HEAD');
        $this->assertStringContainsString('HTTP/1.1 200 OK', $raw);
        $this->assertStringNotContainsString('{"ok":true}', $raw);
    }

    // ---------- Server ----------

    public function testServerReturnsResponseWithoutEmitting(): void
    {
        $server = new Server($this->app());
        $response = $server->handle(new Request('GET', '/hello'));
        $this->assertSame(200, $response->status);
        $this->assertSame('{"hello":"world"}', $response->body());
    }

    public function testServerConvertsUncaughtExceptionTo500(): void
    {
        $app = new Application();
        $app->include(ExplodeController::class);
        $server = new Server($app);

        $response = $server->handle(new Request('GET', '/explode'));
        $this->assertSame(500, $response->status);
        // 行为规范 W09 ✓：统一外壳 ✓（4 位码 ✓ 前 3 位是 HTTP 状态 ✓）
        $this->assertStringContainsString('"code":5000', $response->body());
        $this->assertStringContainsString('内部错误', $response->body());
    }

    public function testServerDebugModeIncludesExceptionDetail(): void
    {
        $app = new Application();
        $app->include(ExplodeController::class);
        $app->debug(true);
        $server = new Server($app);

        $response = $server->handle(new Request('GET', '/explode'));
        $this->assertSame(500, $response->status);
        $this->assertStringContainsString('boom', $response->body());
    }

    // ---------- 请求级作用域（常驻进程） ----------

    public function testScopedInstanceIsReusedWithinOneRequest(): void
    {
        $container = new Container();
        $instance = new \stdClass();
        $container->setScoped(\stdClass::class, $instance);

        $this->assertSame($instance, $container->get(\stdClass::class));
        $this->assertTrue($container->has(\stdClass::class));
    }

    public function testFlushScopedRemovesRequestLevelInstances(): void
    {
        $container = new Container();
        $scoped = new \stdClass();
        $container->setScoped(\stdClass::class, $scoped);
        $container->flushScoped();

        $this->assertFalse($container->has(\stdClass::class));
        // 清理后不再返回原来的请求级实例（自动装配的仍是进程级单例）
        $this->assertNotSame($scoped, $container->get(\stdClass::class));
    }

    public function testGlobalSingletonSurvivesScopedFlush(): void
    {
        $container = new Container();
        $singleton = new \stdClass();
        $container->set(\stdClass::class, $singleton);
        $container->setScoped(\ArrayObject::class, new \ArrayObject());
        $container->flushScoped();

        $this->assertSame($singleton, $container->get(\stdClass::class));
    }

    public function testScopedFactoryCreatesNewInstancePerRequest(): void
    {
        $container = new Container();
        $counter = 0;
        $container->scoped(\stdClass::class, function () use (&$counter): object {
            $counter++;
            return new \stdClass();
        });

        $first = $container->get(\stdClass::class);
        $this->assertSame($first, $container->get(\stdClass::class), '同一请求内复用');

        $container->flushScoped();
        $second = $container->get(\stdClass::class);
        $this->assertNotSame($first, $second, '换请求后重建');
        $this->assertSame(2, $counter);
    }

    public function testApplicationResetClearsScopedDependencies(): void
    {
        $app = new Application();
        $scoped = new \stdClass();
        $app->container()->setScoped(\stdClass::class, $scoped);
        $this->assertSame($scoped, $app->container()->get(\stdClass::class));

        $app->reset();
        $this->assertFalse($app->container()->has(\stdClass::class));
    }

    // ---------- 运行器 ----------

    public function testSwooleRunnerReportsMissingExtension(): void
    {
        if (extension_loaded('swoole')) {
            $this->markTestSkipped('本机已安装 Swoole 扩展');
        }
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Swoole 扩展/');
        (new SwooleRunner())->run(static fn (Request $r): Response => Response::json([]));
    }

    public function testWorkermanRunnerReportsMissingDependency(): void
    {
        if (class_exists(\Workerman\Worker::class)) {
            $this->markTestSkipped('本机已安装 Workerman');
        }
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Workerman/');
        (new WorkermanRunner())->run(static fn (Request $r): Response => Response::json([]));
    }

    public function testPhpServerRunnerIsAvailable(): void
    {
        $this->assertInstanceOf(\Pboot\Server\RunnerInterface::class, new PhpServerRunner());
    }
}
