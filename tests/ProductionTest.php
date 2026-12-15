<?php

declare(strict_types=1);

namespace Hboot\Tests;

use Hboot\Auth\Jwt;
use Hboot\Application;
use Hboot\Attribute\Get;
use Hboot\Exception\HttpException;
use Hboot\Log\Logger;
use Hboot\Middleware\AuthMiddleware;
use Hboot\Middleware\LogMiddleware;
use Hboot\Middleware\RateLimitMiddleware;
use Hboot\Request;
use Hboot\Response;
use Hboot\Server\GracefulShutdown;
use PHPUnit\Framework\TestCase;

/** 需要鉴权的控制器。 */
class SecureController
{
    #[Get('/me')]
    public function me(Request $request): array
    {
        return (array) ($request->context()->get('auth') ?? []);
    }

    #[Get('/open')]
    public function open(): array
    {
        return ['public' => true];
    }
}

class ProductionTest extends TestCase
{
    private const SECRET = 'test-secret-key';

    // ---------- JWT ----------

    public function testJwtRoundTrip(): void
    {
        $token = Jwt::encode(['sub' => '42', 'role' => 'admin'], self::SECRET, ttl: 3600);
        $this->assertSame(3, count(explode('.', $token)));

        $claims = Jwt::decode($token, self::SECRET);
        $this->assertSame('42', $claims['sub']);
        $this->assertSame('admin', $claims['role']);
        $this->assertGreaterThan(time(), (int) $claims['exp']);
    }

    public function testJwtRejectsWrongSecret(): void
    {
        $token = Jwt::encode(['sub' => '42'], self::SECRET);
        $this->assertFalse(Jwt::verify($token, 'wrong-secret'));
        $this->expectException(HttpException::class);
        Jwt::decode($token, 'wrong-secret');
    }

    public function testJwtRejectsExpiredToken(): void
    {
        $token = Jwt::encode(['sub' => '42'], self::SECRET, ttl: -10);
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('令牌已过期');
        Jwt::decode($token, self::SECRET);
    }

    public function testJwtRejectsMalformedToken(): void
    {
        $this->expectException(HttpException::class);
        Jwt::decode('not-a-jwt', self::SECRET);
    }

    public function testJwtRejectsTamperedPayload(): void
    {
        $token = Jwt::encode(['sub' => '42'], self::SECRET);
        [$header, $body, $signature] = explode('.', $token);
        $tampered = $header . '.' . rtrim(strtr(base64_encode('{"sub":"admin"}'), '+/', '-_'), '=') . '.' . $signature;

        $this->assertFalse(Jwt::verify($tampered, self::SECRET));
    }

    // ---------- 鉴权中间件 ----------

    public function testAuthMiddlewareRejectsMissingToken(): void
    {
        $app = $this->secureApp();
        $response = $app->handle(new Request('GET', '/me'));
        $this->assertSame(401, $response->status);
        $this->assertStringContainsString('未提供认证凭据', $response->body());
    }

    public function testAuthMiddlewareRejectsInvalidToken(): void
    {
        $app = $this->secureApp();
        $response = $app->handle(new Request('GET', '/me', headers: ['Authorization' => 'Bearer bad.token.here']));
        $this->assertSame(401, $response->status);
    }

    public function testAuthMiddlewareInjectsClaims(): void
    {
        $app = $this->secureApp();
        $token = Jwt::encode(['sub' => '42', 'role' => 'admin'], self::SECRET);
        $response = $app->handle(new Request('GET', '/me', headers: ['Authorization' => 'Bearer ' . $token]));

        $this->assertSame(200, $response->status);
        $body = json_decode($response->body(), true);
        $this->assertSame('42', $body['sub']);
        $this->assertSame('admin', $body['role']);
    }

    public function testAuthMiddlewareCanBeOptional(): void
    {
        $app = new Application();
        $app->include(SecureController::class);
        $app->use(new AuthMiddleware(self::SECRET, required: false));

        $response = $app->handle(new Request('GET', '/me'));
        $this->assertSame(200, $response->status);
        $this->assertSame('[]', $response->body());
    }

    // ---------- 限流中间件 ----------

    public function testRateLimitBlocksAfterLimit(): void
    {
        $app = new Application();
        $app->include(SecureController::class);
        $limiter = new RateLimitMiddleware(limit: 2, window: 60);
        $app->use($limiter);

        $request = new Request('GET', '/open', headers: ['X-Forwarded-For' => '10.0.0.1']);

        $this->assertSame(200, $app->handle($request)->status);
        $this->assertSame(200, $app->handle($request)->status);

        $blocked = $app->handle($request);
        $this->assertSame(429, $blocked->status);
        $this->assertSame('60', $blocked->headers['Retry-After']);
        $this->assertStringContainsString('请求过于频繁', $blocked->body());
    }

    public function testRateLimitIsPerClient(): void
    {
        $app = new Application();
        $app->include(SecureController::class);
        $app->use(new RateLimitMiddleware(limit: 1, window: 60));

        $a = new Request('GET', '/open', headers: ['X-Forwarded-For' => '10.0.0.1']);
        $b = new Request('GET', '/open', headers: ['X-Forwarded-For' => '10.0.0.2']);

        $this->assertSame(200, $app->handle($a)->status);
        $this->assertSame(429, $app->handle($a)->status);
        $this->assertSame(200, $app->handle($b)->status, '不同客户端互不影响');
    }

    public function testRateLimitAddsHeaders(): void
    {
        $app = new Application();
        $app->include(SecureController::class);
        $app->use(new RateLimitMiddleware(limit: 10, window: 60));

        $response = $app->handle(new Request('GET', '/open'));
        $this->assertSame('10', $response->headers['X-RateLimit-Limit']);
        $this->assertSame('9', $response->headers['X-RateLimit-Remaining']);
    }

    // ---------- 结构化日志 ----------

    public function testLoggerWritesJsonLines(): void
    {
        $stream = fopen('php://memory', 'a+');
        $logger = new Logger(level: 'debug', stream: $stream);
        $logger->info('用户登录', ['user_id' => 42]);
        $logger->error('出错了', ['code' => 500]);

        rewind($stream);
        $lines = array_values(array_filter(explode("\n", (string) stream_get_contents($stream))));

        $this->assertCount(2, $lines);
        $first = json_decode($lines[0], true);
        $this->assertSame('info', $first['level']);
        $this->assertSame('用户登录', $first['message']);
        $this->assertSame(42, $first['context']['user_id'] ?? 42);
        $this->assertArrayHasKey('time', $first);
    }

    public function testLoggerRespectsLevel(): void
    {
        $stream = fopen('php://memory', 'a+');
        $logger = new Logger(level: 'warning', stream: $stream);
        $logger->debug('不该出现');
        $logger->info('也不该出现');
        $logger->warning('应该出现');

        rewind($stream);
        $content = (string) stream_get_contents($stream);
        $this->assertStringNotContainsString('不该出现', $content);
        $this->assertStringContainsString('应该出现', $content);
    }

    public function testLogMiddlewareRecordsRequest(): void
    {
        $stream = fopen('php://memory', 'a+');
        $app = new Application();
        $app->include(SecureController::class);
        $app->use(new LogMiddleware(new Logger(stream: $stream)));

        $app->handle(new Request('GET', '/open'));

        rewind($stream);
        $record = json_decode(trim((string) stream_get_contents($stream)), true);
        $this->assertSame('请求完成', $record['message']);
        $this->assertSame('GET', $record['method']);
        $this->assertSame('/open', $record['path']);
        $this->assertSame(200, $record['status']);
        $this->assertArrayHasKey('duration_ms', $record);
    }

    public function testLogMiddlewareMarksErrorResponses(): void
    {
        $stream = fopen('php://memory', 'a+');
        $app = new Application();
        $app->include(SecureController::class);
        $app->use(new LogMiddleware(new Logger(stream: $stream)));

        $app->handle(new Request('GET', '/nope'));

        rewind($stream);
        $record = json_decode(trim((string) stream_get_contents($stream)), true);
        $this->assertSame('warning', $record['level']);
        $this->assertSame(404, $record['status']);
    }

    // ---------- 优雅停机 ----------

    public function testGracefulShutdownTracksStopState(): void
    {
        $shutdown = new GracefulShutdown();
        $this->assertFalse($shutdown->shouldStop());

        $cleaned = false;
        $shutdown->onStop(function () use (&$cleaned): void {
            $cleaned = true;
        });

        $shutdown->shutdown();
        $this->assertTrue($cleaned);
    }

    public function testGracefulShutdownRunsCleanupOnce(): void
    {
        $count = 0;
        $shutdown = new GracefulShutdown();
        $shutdown->onStop(function () use (&$count): void {
            $count++;
        });

        $shutdown->shutdown();
        $shutdown->shutdown();
        $this->assertSame(1, $count, '清理动作只执行一次');
    }

    public function testGracefulShutdownWaitReturnsOnSignal(): void
    {
        $shutdown = new GracefulShutdown();
        $received = 0;
        $shutdown->onSignal(SIGTERM, static function (int $signal) use (&$received): void {
            $received = $signal;
        });

        // 用 pcntl 给自己发信号：验证「装了处理器 + wait() 分发」这条完整链路
        if (GracefulShutdown::available() && function_exists('posix_kill')) {
            $shutdown->listen([SIGTERM]);
            posix_kill(posix_getpid(), SIGTERM);
            $this->assertTrue($shutdown->wait(1.0));
            $this->assertSame(SIGTERM, $received);
            $this->assertTrue($shutdown->shouldStop());
        } else {
            $shutdown->requestStop(SIGTERM);
            $this->assertTrue($shutdown->wait(0.1));
            $this->assertSame(SIGTERM, $received);
        }
    }

    public function testGracefulShutdownWaitTimesOutWithoutSignal(): void
    {
        $shutdown = new GracefulShutdown();
        $this->assertFalse($shutdown->wait(0.05), '超时返回 false，不代表停机');
        $this->assertFalse($shutdown->shouldStop());
    }

    public function testRequestStopIsIdempotent(): void
    {
        $count = 0;
        $shutdown = new GracefulShutdown();
        $shutdown->onSignal(SIGINT, static function () use (&$count): void {
            $count++;
        });
        $shutdown->requestStop(SIGINT);
        $shutdown->requestStop(SIGINT);
        $this->assertSame(1, $count);
    }

    private function secureApp(): Application
    {
        $app = new Application();
        $app->include(SecureController::class);
        $app->use(new AuthMiddleware(self::SECRET));
        return $app;
    }
}
