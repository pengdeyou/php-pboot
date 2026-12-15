<?php

declare(strict_types=1);

namespace Hboot\Tests;

use Hboot\Application;
use Hboot\Attribute\Depends;
use Hboot\Attribute\Get;
use Hboot\Attribute\Post;
use Hboot\Container;
use Hboot\Model;
use Hboot\Request;
use Hboot\Response;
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

    public function testUnknownPathRaises404(): void
    {
        $this->expectException(\Hboot\Exception\HttpException::class);
        $this->app()->handle(new Request('GET', '/nope'));
    }

    public function testWrongMethodRaises405(): void
    {
        $this->expectException(\Hboot\Exception\HttpException::class);
        $this->expectExceptionMessage('Method Not Allowed');
        $this->app()->handle(new Request('DELETE', '/items'));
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
}
