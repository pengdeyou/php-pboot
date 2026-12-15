<?php

declare(strict_types=1);

namespace Pboot\Tests;

use Pboot\Application;
use Pboot\Attribute\Depends;
use Pboot\Attribute\Get;
use Pboot\Attribute\Post;
use Pboot\Container;
use Pboot\Model;
use Pboot\Request;
use Pboot\Response;
use PHPUnit\Framework\TestCase;

/** 测试用的数据模型。 */
class Item extends Model
{
    public string $name;
    public int $qty = 0;
    public ?string $note = null;
}

/** 测试用的依赖。 */
class Repo
{
    /** @var array<int, string> */
    public array $items = ['a', 'b', 'c'];

    public function find(string $id): ?string
    {
        return in_array($id, $this->items, true) ? $id : null;
    }
}

/** 测试用的控制器。 */
class ItemController
{
    #[Get('/items', summary: '列表')]
    public function index(?string $keyword = null): array
    {
        return $keyword === null ? ['all'] : ['kw:' . $keyword];
    }

    #[Get('/items/{item_id}')]
    public function item(string $item_id): Response
    {
        return Response::json(['id' => $item_id]);
    }

    #[Post('/items')]
    public function create(Item $item): array
    {
        return $item->toArray();
    }

    #[Get('/items/{item_id}/detail')]
    public function detail(string $item_id, #[Depends(Repo::class)] Repo $repo): array
    {
        return ['id' => $item_id, 'found' => $repo->find($item_id) !== null];
    }
}

/** 用 array 参数接请求体的控制器。 */
class ArrayBodyController
{
    #[Post('/echo')]
    public function echo(array $payload): Response
    {
        return Response::json($payload);
    }
}

/** 会抛未捕获异常的控制器。 */
class BrokenController
{
    #[Get('/boom')]
    public function boom(): array
    {
        throw new \RuntimeException(' kaboom ');
    }
}

class ApplicationTest extends TestCase
{
    private function app(): Application
    {
        $app = new Application();
        $app->include(ItemController::class);
        return $app;
    }

    public function testQueryParameterIsInjected(): void
    {
        $response = $this->app()->handle(new Request('GET', '/items', queryParams: ['keyword' => 'php']));
        $this->assertSame(200, $response->status);
        $this->assertSame('["kw:php"]', $response->body());
    }

    public function testPathParameterIsCoercedToDeclaredType(): void
    {
        $response = $this->app()->handle(new Request('GET', '/items/42'));
        $this->assertSame('{"id":"42"}', $response->body());
    }

    public function testRequestBodyIsValidatedAgainstModel(): void
    {
        $response = $this->app()->handle(new Request('POST', '/items', body: ['name' => 'x', 'qty' => '3']));
        $this->assertSame(200, $response->status);
        $this->assertSame('{"name":"x","qty":3,"note":null}', $response->body());
    }

    public function testArrayParameterReceivesRequestBody(): void
    {
        // array / iterable 参数视为请求体（对应 FastAPI 的 dict / list 体参数）
        $app = new Application();
        $app->include(ArrayBodyController::class);

        $request = Request::fromArray(
            'POST',
            '/echo',
            ['CONTENT_TYPE' => 'application/json'],
            [],
            [],
            '{"name":"手机"}'
        );

        $response = $app->handle($request);
        $this->assertSame(200, $response->status);
        $this->assertSame('{"name":"手机"}', $response->body());
    }

    public function testValidationFailureReturns422(): void
    {
        $response = $this->app()->handle(new Request('POST', '/items', body: ['qty' => 1]));
        $this->assertSame(422, $response->status);
        $this->assertStringContainsString('field required', $response->body());
    }

    public function testDependencyIsInjected(): void
    {
        $response = $this->app()->handle(new Request('GET', '/items/a/detail'));
        $this->assertSame('{"id":"a","found":true}', $response->body());
    }

    public function testUnknownPathReturns404(): void
    {
        $response = $this->app()->handle(new Request('GET', '/nope'));
        $this->assertSame(404, $response->status);
        $this->assertStringContainsString('Not Found', $response->body());
    }

    public function testWrongMethodReturns405(): void
    {
        $response = $this->app()->handle(new Request('DELETE', '/items'));
        $this->assertSame(405, $response->status);
        $this->assertStringContainsString('Method Not Allowed', $response->body());
    }

    public function testContainerResolvesSingleton(): void
    {
        $repo = new Repo();
        $container = new Container([Repo::class => $repo]);
        $app = new Application($container);
        $app->include(ItemController::class);
        $this->assertSame($repo, $container->get(Repo::class));
    }

    public function testOpenApiDocumentIsGenerated(): void
    {
        $doc = $this->app()->openApi();
        $this->assertSame('3.1.0', $doc['openapi']);
        $this->assertArrayHasKey('/items', $doc['paths']);
        $this->assertArrayHasKey('get', $doc['paths']['/items']);
        $this->assertArrayHasKey('post', $doc['paths']['/items']);
        $this->assertSame('列表', $doc['paths']['/items']['get']['summary']);
    }

    // ---------- 中间件链 ----------

    public function testMiddlewareChainOrderIsLastRegisteredOutermost(): void
    {
        $order = [];
        $app = $this->app();
        $app->use(function (Request $request, callable $next) use (&$order): Response {
            $order[] = 'm1-before';
            $response = $next($request);
            $order[] = 'm1-after';
            return $response;
        });
        $app->use(function (Request $request, callable $next) use (&$order): Response {
            $order[] = 'm2-before';
            $response = $next($request);
            $order[] = 'm2-after';
            return $response;
        });

        $app->handle(new Request('GET', '/items'));
        // 与 FastAPI / Starlette 一致：最后注册的中间件在最外层、先执行
        $this->assertSame(['m2-before', 'm1-before', 'm1-after', 'm2-after'], $order);
    }

    public function testMiddlewareCanAddResponseHeaders(): void
    {
        $app = $this->app();
        $app->use(function (Request $request, callable $next): Response {
            $response = $next($request);
            $response->headers['X-Powered-By'] = 'pboot';
            return $response;
        });

        $response = $app->handle(new Request('GET', '/items'));
        $this->assertSame('pboot', $response->headers['X-Powered-By']);
    }

    public function testMiddlewareCanShortCircuit(): void
    {
        $app = $this->app();
        $app->use(fn (Request $request, callable $next): Response => Response::json(['blocked' => true], 403));

        $response = $app->handle(new Request('GET', '/items'));
        $this->assertSame(403, $response->status);
        $this->assertSame('{"blocked":true}', $response->body());
    }

    public function testCorsMiddlewareHandlesPreflight(): void
    {
        $app = $this->app();
        $app->use(new \Pboot\Middleware\CorsMiddleware(['https://example.com']));

        $response = $app->handle(new Request('OPTIONS', '/items', headers: ['Origin' => 'https://example.com']));
        $this->assertSame(204, $response->status);
        $this->assertSame('https://example.com', $response->headers['Access-Control-Allow-Origin']);
    }

    // ---------- 异常处理器 ----------

    public function testCustomExceptionHandlerIsUsed(): void
    {
        $app = $this->app();
        $app->exceptionHandler(
            \Pboot\Exception\HttpException::class,
            fn (\Throwable $e, Request $request): Response => Response::json(['code' => 'E_CUSTOM', 'msg' => $e->getMessage()], 400)
        );

        $response = $app->handle(new Request('GET', '/nope'));
        $this->assertSame(400, $response->status);
        $this->assertStringContainsString('E_CUSTOM', $response->body());
    }

    public function testCatchAllExceptionHandlerCoversUnknownErrors(): void
    {
        $app = new Application();
        $app->include(BrokenController::class);
        $app->exceptionHandler(
            \Throwable::class,
            fn (\Throwable $e, Request $request): Response => Response::json(['detail' => 'boom'], 500)
        );

        $response = $app->handle(new Request('GET', '/boom'));
        $this->assertSame(500, $response->status);
        $this->assertStringContainsString('boom', $response->body());
    }

    public function testSpecificHandlerWinsOverCatchAll(): void
    {
        $app = $this->app();
        $app->exceptionHandler(\Throwable::class, fn (\Throwable $e, Request $r): Response => Response::json(['detail' => 'catch-all'], 500));
        $app->exceptionHandler(
            \Pboot\Exception\HttpException::class,
            fn (\Throwable $e, Request $r): Response => Response::json(['detail' => 'specific'], 400)
        );

        // 精确类型优先于 Throwable 兜底
        $this->assertSame(400, $app->handle(new Request('GET', '/nope'))->status);
    }

    public function testUnexpectedErrorPropagatesOutOfApplication(): void
    {
        $app = new Application();
        $app->include(BrokenController::class);

        // 意外异常不吞：向上抛给最外层（Server）转 500，
        // 这样中间件（如事务中间件）才能感知失败并回滚
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(' kaboom ');
        $app->handle(new Request('GET', '/boom'));
    }

    public function testHttpExceptionStillConvertsToResponse(): void
    {
        // 预期内的异常（404 / 422）仍然转成响应
        $response = $this->app()->handle(new Request('GET', '/nope'));
        $this->assertSame(404, $response->status);
    }

    // ---------- 请求体 JSON 自动解析 ----------

    public function testJsonBodyIsParsedAutomatically(): void
    {
        $request = Request::fromArray(
            'POST',
            '/items',
            ['CONTENT_TYPE' => 'application/json'],
            [],
            [],
            '{"name":"手机","qty":"3"}'
        );

        $this->assertSame('{"name":"手机","qty":"3"}', $request->rawBody);
        $this->assertSame(['name' => '手机', 'qty' => '3'], $request->body);

        $response = $this->app()->handle($request);
        $this->assertSame(200, $response->status);
        $this->assertSame('{"name":"手机","qty":3,"note":null}', $response->body());
    }

    public function testMalformedJsonBodyRaises400(): void
    {
        // 解析阶段就抛 400
        try {
            Request::fromArray('POST', '/items', ['CONTENT_TYPE' => 'application/json'], [], [], '{invalid json');
            $this->fail('应当抛出 400');
        } catch (\Pboot\Exception\HttpException $e) {
            $this->assertSame(400, $e->statusCode);
            $this->assertStringContainsString('JSON 解析失败', $e->getMessage());
        }
    }

    public function testHandleGlobalsReturnsResponseWithoutCrashing(): void
    {
        // CLI 环境下没有请求头与请求体，路径为 '/'，无匹配路由 → 404 响应
        $response = $this->app()->handleGlobals();
        $this->assertSame(404, $response->status);
    }

    public function testExceptionHandlerReceivesExceptionAndRequest(): void
    {
        $app = new Application();
        $app->include(BrokenController::class);

        $seen = null;
        $app->exceptionHandler(\RuntimeException::class, function (\Throwable $e, Request $request) use (&$seen): Response {
            $seen = ['message' => $e->getMessage(), 'path' => $request->path];
            return Response::json(['detail' => 'handled'], 500);
        });

        $response = $app->handle(new Request('GET', '/boom'));
        $this->assertSame(500, $response->status);
        $this->assertSame(['message' => ' kaboom ', 'path' => '/boom'], $seen);
    }

    public function testFormEncodedBodyIsParsed(): void
    {
        $request = Request::fromArray(
            'POST',
            '/items',
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            [],
            [],
            'name=键盘&qty=2'
        );

        $this->assertSame(['name' => '键盘', 'qty' => '2'], $request->body);
    }

    public function testRequestHeadersAreExtractedFromServer(): void
    {
        $request = Request::fromArray('GET', '/items', ['HTTP_X_REQUEST_ID' => 'abc-123']);
        $this->assertSame('abc-123', $request->header('X-Request-Id'));
    }
}
