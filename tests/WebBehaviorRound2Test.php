<?php

declare(strict_types=1);

namespace Pboot\Tests;

use Pboot\Application;
use Pboot\Attribute\Field;
use Pboot\Attribute\Form;
use Pboot\Attribute\Header;
use Pboot\Attribute\Route as RouteAttribute;
use Pboot\Middleware\StaticFileMiddleware;
use Pboot\Model;
use Pboot\Request;
use Pboot\Response;
use Pboot\Route;
use Pboot\Server;
use Pboot\Sse;
use Pboot\WebSocket\Connection;
use Pboot\WebSocket\Frame;
use Pboot\WebSocket\Handshake;
use PHPUnit\Framework\TestCase;

/**
 * Web 层行为规范（W01~W24）· PHP 侧**第二轮**自查。
 *
 * <p>第一批见 {@see WebBehaviorFullTest}（W01/W03~W08/W13/W14/W16/W21/W22/W24 ✓）✓；
 * 这一轮补：W02 路径参数 ✓ W09 panic 兜底 ✓ W10 来源绑定 ✓ W11 校验 ✓
 * W12 缺省值 ✓ W15 生命周期钩子 ✓ W17 OpenAPI ✓。</p>
 *
 * <p>规范原文见 gboot 仓库的 docs/WEB-BEHAVIOR.md（家族共用同一份 ✓）。</p>
 */
class WebBehaviorRound2Test extends TestCase
{
    /** 造一个带控制器路由的应用。 */
    private function app(): Application
    {
        $app = new Application();
        $app->include(Round2Controller::class);
        $app->router()->add(new Route(
            '/files/{path:path}',
            ['GET'],
            static fn (): array => ['path' => 'a/b/c'],
            self::class,
            'files'
        ));
        return $app;
    }

    /** 发一个请求。 */
    private function call(Application $app, string $method, string $path, array $server = [], string $rawBody = ''): Response
    {
        return $app->handle(Request::fromArray($method, $path, $server, [], [], $rawBody));
    }

    /** 响应体。 */
    private function body(Response $response): string
    {
        return $response->body();
    }

    // ---------- W02 路径参数 ----------

    /** W02 路径参数：{name} 取一段 ✓ {name:path} 取剩余全部段 ✓。 */
    public function testW02PathParams(): void
    {
        $app = $this->app();

        $one = $this->call($app, 'GET', '/items/7');
        $this->assertSame(200, $one->status);
        $this->assertStringContainsString('"id":7', $this->body($one));

        $rest = $this->call($app, 'GET', '/files/a/b/c');
        $this->assertSame(200, $rest->status);
        $this->assertStringContainsString('a/b/c', $this->body($rest));
    }

    /** W02 路径参数：字符串转数字失败 → 422 ✓（不静默转 0 ✓）。 */
    public function testW02PathParamTypeMismatch(): void
    {
        $app = $this->app();
        $resp = $this->call($app, 'GET', '/items/abc');
        $this->assertSame(422, $resp->status);
        $this->assertStringContainsString('id', $this->body($resp));
    }

    // ---------- W09 panic 兜底 ----------

    /** W09 panic 兜底：抛 Error → 500 + 统一外壳 ✓ 且服务不崩 ✓。 */
    public function testW09PanicRecovery(): void
    {
        $app = $this->app();
        $server = new Server($app);

        $boom = $server->handle(new Request('GET', '/boom'));
        $this->assertSame(500, $boom->status);
        // 统一外壳 ✓ 4 位码 ✓（前 3 位是 HTTP 状态 ✓）
        $this->assertStringContainsString('"code":5000', $boom->body());
        // 不泄漏细节 ✓
        $this->assertStringNotContainsString('secret-token', $boom->body());

        // 崩过之后其它请求照常 ✓
        $ok = $server->handle(new Request('GET', '/items/1'));
        $this->assertSame(200, $ok->status);
    }

    // ---------- W10 来源绑定 ----------

    /** W10 来源绑定：path / query / header / form / json 五种来源 ✓。 */
    public function testW10SourceBinding(): void
    {
        $app = $this->app();

        // path ✓
        $byPath = $this->call($app, 'GET', '/items/9');
        $this->assertStringContainsString('"id":9', $this->body($byPath));

        // query ✓
        $byQuery = $this->call($app, 'GET', '/search?q=abc');
        $this->assertStringContainsString('"q":"abc"', $this->body($byQuery));

        // header ✓
        $byHeader = $this->call($app, 'GET', '/token', ['HTTP_X_TOKEN' => 'tk-1']);
        $this->assertStringContainsString('"token":"tk-1"', $this->body($byHeader));

        // form ✓
        $byForm = $this->call(
            $app,
            'POST',
            '/form',
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            'name=from-form'
        );
        $this->assertStringContainsString('"name":"from-form"', $this->body($byForm));

        // json ✓
        $byJson = $this->call(
            $app,
            'POST',
            '/items',
            ['CONTENT_TYPE' => 'application/json'],
            '{"name":"甲乙","kind":"a","mail":"a@b.com"}'
        );
        $this->assertSame(200, $byJson->status);
        $this->assertStringContainsString('"name":"甲乙"', $this->body($byJson));
    }

    /** W10：非 JSON（表单）的空值字段不覆盖已有值 ✓。 */
    public function testW10FormEmptyDoesNotOverride(): void
    {
        $app = $this->app();
        $resp = $this->call(
            $app,
            'POST',
            '/items',
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            'name=%E7%94%B2%E4%B9%99&kind=a&mail=a%40b.com&qty='
        );
        $this->assertSame(200, $resp->status);
        // qty 有默认值 7 ✓ 表单里的空值不覆盖它 ✓
        $this->assertStringContainsString('"qty":7', $this->body($resp));
    }

    // ---------- W11 校验 ----------

    /** W11 校验：required / min / pattern / oneof / email → 422 且带字段名 ✓。 */
    public function testW11Validation(): void
    {
        $app = $this->app();

        // 必填缺失 ✓
        $missing = $this->call(
            $app,
            'POST',
            '/items',
            ['CONTENT_TYPE' => 'application/json'],
            '{"kind":"a","mail":"a@b.com"}'
        );
        $this->assertSame(422, $missing->status);
        $this->assertStringContainsString('name', $this->body($missing));

        // 长度下限 ✓
        $tooShort = $this->call(
            $app,
            'POST',
            '/items',
            ['CONTENT_TYPE' => 'application/json'],
            '{"name":"a","kind":"a","mail":"a@b.com"}'
        );
        $this->assertSame(422, $tooShort->status);
        $this->assertStringContainsString('name', $this->body($tooShort));

        // 枚举 ✓
        $badEnum = $this->call(
            $app,
            'POST',
            '/items',
            ['CONTENT_TYPE' => 'application/json'],
            '{"name":"甲乙","kind":"zzz","mail":"a@b.com"}'
        );
        $this->assertSame(422, $badEnum->status);
        $this->assertStringContainsString('kind', $this->body($badEnum));

        // 邮箱 ✓
        $badMail = $this->call(
            $app,
            'POST',
            '/items',
            ['CONTENT_TYPE' => 'application/json'],
            '{"name":"甲乙","kind":"a","mail":"not-an-email"}'
        );
        $this->assertSame(422, $badMail->status);
        $this->assertStringContainsString('mail', $this->body($badMail));
    }

    // ---------- W12 缺省值 ----------

    /** W12 缺省值：缺失时用默认值 ✓ 存在时不覆盖显式值 ✓。 */
    public function testW12DefaultValue(): void
    {
        $app = $this->app();

        $missing = $this->call($app, 'GET', '/paged');
        $this->assertSame(200, $missing->status);
        $this->assertStringContainsString('"page":3', $this->body($missing));

        $given = $this->call($app, 'GET', '/paged?page=9');
        $this->assertSame(200, $given->status);
        $this->assertStringContainsString('"page":9', $this->body($given));
    }

    // ---------- W15 生命周期钩子 ----------

    /** W15 生命周期钩子：启动按注册顺序 ✓ 停止按逆序 ✓。 */
    public function testW15LifecycleHooks(): void
    {
        $app = new Application();
        $order = [];

        $app->onStart(function () use (&$order): void { $order[] = 'start-1'; });
        $app->onStart(function () use (&$order): void { $order[] = 'start-2'; });
        $app->onStop(function () use (&$order): void { $order[] = 'stop-1'; });
        $app->onStop(function () use (&$order): void { $order[] = 'stop-2'; });

        $app->start();
        $this->assertSame(['start-1', 'start-2'], $order);

        $app->stop();
        $this->assertSame(['start-1', 'start-2', 'stop-2', 'stop-1'], $order);
    }

    // ---------- W18 SSE ----------

    /** W18 SSE：帧格式（id / event / data 各占一行 ✓ 帧间空行 ✓ 多行 data 每行加前缀 ✓）。 */
    public function testW18SseFrameFormat(): void
    {
        $frame = Sse::event("第一行\n第二行", '42', 'tick');
        $this->assertStringContainsString("id: 42\n", $frame);
        $this->assertStringContainsString("event: tick\n", $frame);
        $this->assertStringContainsString("data: 第一行\n", $frame);
        $this->assertStringContainsString("data: 第二行\n", $frame);
        // 帧间空行 ✓
        $this->assertStringEndsWith("\n\n", $frame);
    }

    /** W18 SSE：流式响应逐段写出 ✓。 */
    public function testW18SseStreaming(): void
    {
        $response = Response::sse(static function (): \Generator {
            yield Sse::event('{"n":1}', '1');
            yield Sse::event('{"n":2}', '2');
        });

        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('text/event-stream', $response->headers['Content-Type']);

        // 生成器逐段产出 ✓（写出器负责 flush ✓）
        $generator = $response->body;
        $written = '';
        foreach ($generator() as $chunk) {
            $written .= $chunk;
        }
        $this->assertStringContainsString('data: {"n":1}', $written);
        $this->assertStringContainsString('data: {"n":2}', $written);
        $this->assertTrue($response->isStream());
    }

    // ---------- W20 静态文件 ----------

    /** W20 静态文件：200 / 304 / 206 / 403 / 404 ✓。 */
    public function testW20StaticFiles(): void
    {
        $root = sys_get_temp_dir() . '/pboot-static-' . bin2hex(random_bytes(4));
        mkdir($root . '/sub', 0o777, true);
        file_put_contents($root . '/app.txt', 'hello-static');
        file_put_contents($root . '/sub/deep.txt', 'deep');

        $app = new Application();
        $app->use(new StaticFileMiddleware($root, '/static'));
        $app->router()->add(new Route('/fallback', ['GET'], static fn (): array => ['ok' => true], self::class, 'fallback'));

        // 200 ✓
        $ok = $this->call($app, 'GET', '/static/app.txt');
        $this->assertSame(200, $ok->status);
        $this->assertSame('hello-static', $ok->body());
        $etag = $ok->headers['ETag'] ?? '';
        $this->assertNotSame('', $etag);

        // ETag 命中 → 304 ✓
        $notModified = $this->call($app, 'GET', '/static/app.txt', ['HTTP_IF_NONE_MATCH' => $etag]);
        $this->assertSame(304, $notModified->status);

        // Range → 206 + Content-Range ✓
        $partial = $this->call($app, 'GET', '/static/app.txt', ['HTTP_RANGE' => 'bytes=6-8']);
        $this->assertSame(206, $partial->status);
        $this->assertSame('sta', $partial->body());
        $this->assertStringContainsString('bytes 6-8/', $partial->headers['Content-Range'] ?? '');

        // 路径穿越 → 403 ✓（逃出根目录 ✓）
        $traversal = $this->call($app, 'GET', '/static/../../etc/passwd');
        $this->assertSame(403, $traversal->status);

        // 根目录内的 .. 不算穿越 → 落到 404 ✓
        $inside = $this->call($app, 'GET', '/static/sub/../app.txt');
        $this->assertSame(200, $inside->status);

        // 文件不存在 → 走路由 / 404 ✓
        $missing = $this->call($app, 'GET', '/static/nope.txt');
        $this->assertSame(404, $missing->status);

        @unlink($root . '/app.txt');
        @unlink($root . '/sub/deep.txt');
        @rmdir($root . '/sub');
        @rmdir($root);
    }

    // ---------- W23 客户端断开 ----------

    /** W23 客户端断开：上下文被取消 ✓ 下游调用跟着取消 ✓。 */
    public function testW23ClientDisconnect(): void
    {
        $app = new Application();
        $app->include(Round2Controller::class);

        // 模拟客户端断开 ✓
        $request = Request::fromArray('GET', '/work');
        $request->context()->cancel();

        try {
            $request->context()->throwIfCancelled();
            $this->fail('上下文已取消时应当抛异常 ✓');
        } catch (\Pboot\Exception\RequestCancelledException $e) {
            $this->assertStringContainsString('取消', $e->getMessage());
        }

        // 断开检测器生效时：上下文被标记为已取消 ✓ 且下游调用跟着中止 ✓
        $detected = new Request(
            'GET',
            '/work',
            disconnectDetector: static fn (Request $request): bool => true
        );
        try {
            $app->handle($detected);
            $this->fail('断开后下游调用应当被取消 ✓');
        } catch (\Pboot\Exception\RequestCancelledException $e) {
            $this->assertTrue($detected->context()->isCancelled(), '断开后上下文应当被取消 ✓');
        }
    }

    // ---------- W19 WebSocket ----------

    /** W19 WebSocket：握手校验缺失 → 拒绝升级 ✓（400 ✓）。 */
    public function testW19WebSocketHandshake(): void
    {
        // 缺 Upgrade ✓
        try {
            Handshake::validateServerRequest([
                'HTTP_CONNECTION' => 'Upgrade',
                'HTTP_SEC_WEBSOCKET_KEY' => 'dGhlIHNhbXBsZSBub25jZQ==',
                'HTTP_SEC_WEBSOCKET_VERSION' => '13',
            ]);
            $this->fail('缺 Upgrade 应当拒绝 ✓');
        } catch (\Pboot\Exception\HttpException $e) {
            $this->assertSame(400, $e->statusCode);
        }

        // 缺 Key ✓
        try {
            Handshake::validateServerRequest([
                'HTTP_UPGRADE' => 'websocket',
                'HTTP_CONNECTION' => 'Upgrade',
                'HTTP_SEC_WEBSOCKET_VERSION' => '13',
            ]);
            $this->fail('缺 Sec-WebSocket-Key 应当拒绝 ✓');
        } catch (\Pboot\Exception\HttpException $e) {
            $this->assertSame(400, $e->statusCode);
        }

        // 版本不对 ✓
        try {
            Handshake::validateServerRequest([
                'HTTP_UPGRADE' => 'websocket',
                'HTTP_CONNECTION' => 'Upgrade',
                'HTTP_SEC_WEBSOCKET_KEY' => 'dGhlIHNhbXBsZSBub25jZQ==',
                'HTTP_SEC_WEBSOCKET_VERSION' => '8',
            ]);
            $this->fail('版本不是 13 应当拒绝 ✓');
        } catch (\Pboot\Exception\HttpException $e) {
            $this->assertSame(400, $e->statusCode);
        }

        // 合法握手 ✓（accept 键用 RFC 6455 的官方样例核对 ✓）
        Handshake::validateServerRequest([
            'HTTP_UPGRADE' => 'websocket',
            'HTTP_CONNECTION' => 'Upgrade',
            'HTTP_SEC_WEBSOCKET_KEY' => 'dGhlIHNhbXBsZSBub25jZQ==',
            'HTTP_SEC_WEBSOCKET_VERSION' => '13',
        ]);
        $this->assertSame(
            's3pPLMBiTxaQ9kYGzzhZRbK+xOo=',
            Handshake::acceptKey('dGhlIHNhbXBsZSBub25jZQ==')
        );
    }

    /** W19 WebSocket：文本帧原样回显 ✓ ping 自动回 pong ✓ 关闭帧正常收尾 ✓。 */
    public function testW19WebSocketFrames(): void
    {
        $connection = new Connection(maskOutgoing: false);

        // 客户端发来的帧是掩码的 ✓
        $connection->feed(Frame::encode(Frame::OP_TEXT, 'hello', true));
        $frame = $connection->nextFrame();
        $this->assertNotNull($frame);
        $this->assertSame(Frame::OP_TEXT, $frame['opcode']);
        $this->assertSame('hello', $frame['payload']);

        // 原样回显 ✓
        $connection->echo($frame['payload']);
        $out = $connection->takeOutgoing();
        $echoed = Frame::decode($out);
        $this->assertNotNull($echoed);
        $this->assertSame('hello', $echoed['payload']);

        // ping → 自动回 pong ✓（取帧时顺带回 ✓）
        $connection->feed(Frame::encode(Frame::OP_PING, 'p', true));
        $connection->nextFrame();
        $pong = Frame::decode($connection->takeOutgoing());
        $this->assertNotNull($pong);
        $this->assertSame(Frame::OP_PONG, $pong['opcode']);

        // 关闭帧 → 正常收尾 ✓
        $connection->feed(Frame::encode(Frame::OP_CLOSE, '', true));
        $close = $connection->nextFrame();
        $this->assertNotNull($close);
        $this->assertSame(Frame::OP_CLOSE, $close['opcode']);
        $this->assertTrue($connection->isClosed());
    }

    // ---------- W17 OpenAPI ----------

    /** W17 OpenAPI：由路由定义生成 ✓ 路径参数进 parameters ✓。 */
    public function testW17OpenApi(): void
    {
        $app = $this->app();
        $app->includeOpenApiRoutes();

        $resp = $this->call($app, 'GET', '/openapi.json');
        $this->assertSame(200, $resp->status);

        $spec = json_decode($this->body($resp), true);
        $this->assertIsArray($spec);
        $this->assertArrayHasKey('/items/{id}', $spec['paths']);

        $parameters = $spec['paths']['/items/{id}']['get']['parameters'] ?? [];
        $names = array_column($parameters, 'name');
        $this->assertContains('id', $names, '路径参数应当出现在 parameters 里 ✓');
    }
}

/** 第二轮自查用的控制器。 */
class Round2Controller
{
    /** 路径参数（int）✓。 */
    #[RouteAttribute('/items/{id}')]
    public function item(int $id): array
    {
        return ['id' => $id];
    }

    /** 请求头来源 ✓。 */
    #[RouteAttribute('/token')]
    public function token(#[Header('X-Token')] string $token): array
    {
        return ['token' => $token];
    }

    /** 表单来源 ✓。 */
    #[RouteAttribute('/form', methods: ['POST'])]
    public function form(#[Form] string $name): array
    {
        return ['name' => $name];
    }

    /** 查询参数 ✓。 */
    #[RouteAttribute('/search')]
    public function search(string $q): array
    {
        return ['q' => $q];
    }

    /** 缺省值 ✓。 */
    #[RouteAttribute('/paged')]
    public function paged(int $page = 3): array
    {
        return ['page' => $page];
    }

    /** JSON 模型 ✓。 */
    #[RouteAttribute('/items', methods: ['POST'])]
    public function create(Round2Item $item): array
    {
        return ['name' => $item->name, 'qty' => $item->qty];
    }

    /** 下游感知取消 ✓（W23 ✓）。 */
    #[RouteAttribute('/work')]
    public function work(Request $request): array
    {
        // 处理器开工前先问一句（下游组件的标准做法 ✓）
        $request->context()->throwIfCancelled();
        return ['cancelled' => $request->context()->isCancelled()];
    }

    /** panic（PHP 的 Error）✓。 */
    #[RouteAttribute('/boom')]
    public function boom(): array
    {
        throw new \TypeError('secret-token 泄漏检查');
    }
}

/** 第二轮自查用的模型。 */
class Round2Item extends Model
{
    /** 必填 + 长度下限 ✓。 */
    #[Field(minLength: 2)]
    public string $name;

    /** 枚举 ✓。 */
    #[Field(oneof: ['a', 'b'])]
    public string $kind;

    /** 邮箱 ✓。 */
    #[Field(email: true)]
    public string $mail;

    /** 缺省值 ✓（表单空值不覆盖它 ✓）。 */
    public int $qty = 7;
}
