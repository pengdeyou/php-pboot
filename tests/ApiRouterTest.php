<?php

declare(strict_types=1);

namespace Hboot\Tests;

use Hboot\ApiRouter;
use Hboot\Application;
use Hboot\Attribute\Get;
use Hboot\Model;
use Hboot\Request;
use PHPUnit\Framework\TestCase;

/** 分组路由用的控制器。 */
class GroupController
{
    #[Get('/items')]
    public function index(): array
    {
        return ['scope' => 'plain'];
    }

    public function grouped(): array
    {
        return ['scope' => 'grouped'];
    }

    public function health(): array
    {
        return ['status' => 'up'];
    }
}

/** 分组路由用的模型。 */
class GroupItem extends Model
{
    public string $name;
}

class ApiRouterTest extends TestCase
{
    public function testRouterGroupAddsPrefix(): void
    {
        $app = new Application();
        $app->include(GroupController::class);

        $api = new ApiRouter(prefix: '/api/v1', tags: ['商品']);
        $api->get('/items', [GroupController::class, 'grouped']);
        $app->includeRouter($api);

        // 原路径仍然可用
        $this->assertSame('{"scope":"plain"}', $app->handle(new Request('GET', '/items'))->body());
        // 带前缀的路径
        $this->assertSame('{"scope":"grouped"}', $app->handle(new Request('GET', '/api/v1/items'))->body());
    }

    public function testGroupClosureStyle(): void
    {
        $app = new Application();
        $app->group('/admin', function (ApiRouter $router): void {
            $router->get('/health', [GroupController::class, 'health']);
        }, ['管理']);

        $response = $app->handle(new Request('GET', '/admin/health'));
        $this->assertSame(200, $response->status);
        $this->assertSame('{"status":"up"}', $response->body());
    }

    public function testNestedRoutersCombinePrefixAndTags(): void
    {
        $inner = new ApiRouter(prefix: '/inner', tags: ['内层']);
        $inner->get('/ping', [GroupController::class, 'health']);

        $outer = new ApiRouter(prefix: '/api', tags: ['外层']);
        $outer->include($inner);
        $outer->get('/ping', [GroupController::class, 'health']);

        $app = new Application();
        $app->includeRouter($outer);

        $this->assertSame(200, $app->handle(new Request('GET', '/api/ping'))->status);
        $this->assertSame(200, $app->handle(new Request('GET', '/api/inner/ping'))->status);

        // 标签合并：外层 + 内层
        $doc = $app->openApi();
        $this->assertSame(['外层'], $doc['paths']['/api/ping']['get']['tags']);
        $this->assertSame(['外层', '内层'], $doc['paths']['/api/inner/ping']['get']['tags']);
    }

    public function testPathJoiningNormalizesSlashes(): void
    {
        $this->assertSame('/api/v1/items', ApiRouter::joinPath('/api/v1', '/items'));
        $this->assertSame('/api/v1/items', ApiRouter::joinPath('/api/v1/', 'items'));
        $this->assertSame('/api/v1/items', ApiRouter::joinPath('/api/v1', '/items/'));
        $this->assertSame('/', ApiRouter::joinPath('', ''));
        $this->assertSame('/', ApiRouter::joinPath('/', '/'));
    }

    public function testGroupedRouteKeepsParameterResolution(): void
    {
        $app = new Application();
        $api = new ApiRouter(prefix: '/api');
        $api->get('/echo/{id}', [ParamController::class, 'echo']);
        $app->includeRouter($api);

        $response = $app->handle(new Request('GET', '/api/echo/42'));
        $this->assertSame('{"id":42}', $response->body());
    }

    public function testGroupedRouteKeepsModelValidation(): void
    {
        $app = new Application();
        $api = new ApiRouter(prefix: '/api');
        $api->post('/items', [ParamController::class, 'create']);
        $app->includeRouter($api);

        $bad = Request::fromArray('POST', '/api/items', ['CONTENT_TYPE' => 'application/json'], [], [], '{"qty":1}');
        $this->assertSame(422, $app->handle($bad)->status);

        $good = Request::fromArray('POST', '/api/items', ['CONTENT_TYPE' => 'application/json'], [], [], '{"name":"手机"}');
        $response = $app->handle($good);
        $this->assertSame(200, $response->status);
        $this->assertSame('{"name":"手机"}', $response->body());
    }
}

/** 带参数与模型的控制器。 */
class ParamController
{
    public function echo(int $id): array
    {
        return ['id' => $id];
    }

    public function create(GroupItem $item): array
    {
        return $item->toArray();
    }
}
