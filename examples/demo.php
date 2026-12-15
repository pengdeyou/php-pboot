<?php

/**
 * pboot 演示：中间件链 + 异常处理器 + 请求体 JSON 自动解析。
 *
 * <p>运行：{@code php examples/demo.php}</p>
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Pboot\Application;
use Pboot\Attribute\Delete;
use Pboot\Attribute\Depends;
use Pboot\Attribute\Get;
use Pboot\Attribute\Post;
use Pboot\Exception\HttpException;
use Pboot\Middleware\CorsMiddleware;
use Pboot\Model;
use Pboot\Request;
use Pboot\Response;

/** 数据模型（Pydantic 风格）。 */
final class Item extends Model
{
    public string $name;
    public int $qty = 0;
    public ?string $note = null;
}

/** 仓储（演示依赖注入）。 */
final class ItemRepo
{
    /** @var array<int, array{id:int,name:string,qty:int}> */
    private array $items = [
        ['id' => 1, 'name' => '手机', 'qty' => 10],
        ['id' => 2, 'name' => '键盘', 'qty' => 5],
    ];

    /** @return array<int, array{id:int,name:string,qty:int}> */
    public function all(): array
    {
        return $this->items;
    }

    public function find(int $id): ?array
    {
        foreach ($this->items as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }
        return null;
    }

    public function add(string $name, int $qty): array
    {
        $item = ['id' => count($this->items) + 1, 'name' => $name, 'qty' => $qty];
        $this->items[] = $item;
        return $item;
    }
}

/** 业务异常。 */
final class BizException extends RuntimeException
{
}

/** 控制器。 */
final class ItemController
{
    #[Get('/items', summary: '列表')]
    public function index(#[Depends(ItemRepo::class)] ItemRepo $repo): array
    {
        return $repo->all();
    }

    #[Get('/items/{item_id}', summary: '单个')]
    public function item(int $item_id, #[Depends(ItemRepo::class)] ItemRepo $repo): array
    {
        $item = $repo->find($item_id);
        if ($item === null) {
            throw new BizException("物品 {$item_id} 不存在");
        }
        return $item;
    }

    #[Get('/me', summary: '当前用户（读请求上下文）')]
    public function me(Request $request): array
    {
        // 从请求上下文读当前用户（中间件写入的）
        return ['user' => $request->context()->get('user')];
    }

    #[Post('/items', summary: '新建')]
    public function create(Item $item, #[Depends(ItemRepo::class)] ItemRepo $repo): Response
    {
        return Response::json($repo->add($item->name, $item->qty), 201);
    }

    #[Delete('/items/{item_id}')]
    public function remove(int $item_id): Response
    {
        return Response::json(['deleted' => $item_id], 204);
    }
}

// ---- 组装应用 ----

$app = new Application();

/** 中间件 1：计时（注册在前 → 在内层）。 */
$app->use(function (Request $request, callable $next): Response {
    $start = microtime(true);
    $response = $next($request);
    $response->headers['X-Time'] = sprintf('%.4fms', (microtime(true) - $start) * 1000);
    return $response;
});

/** 中间件 2：访问日志（注册在后 → 更外层，先执行）。 */
$app->use(function (Request $request, callable $next): Response {
    $response = $next($request);
    printf("  [log] %s %s -> %d\n", $request->method, $request->path, $response->status);
    return $response;
});

/** 中间件 3：跨域。 */
$app->use(new CorsMiddleware());

/** 中间件 4：请求上下文（当前用户 + 追踪 ID）。 */
$app->use(function (Request $request, callable $next): Response {
    $request->context()->set('user', ['id' => 7, 'name' => '张三']);
    $response = $next($request);
    $response->headers['X-Request-Id'] = 'demo-' . substr(md5($request->path), 0, 8);
    return $response;
});

/** 异常处理器：业务异常转 404，其它异常转 500。 */
$app->exceptionHandler(BizException::class, static fn (Throwable $e): Response
    => Response::json(['detail' => $e->getMessage()], 404));

$app->include(ItemController::class);

// ---- 发请求 ----

$requests = [
    'GET /items' => Request::fromArray('GET', '/items'),
    'GET /items/1' => Request::fromArray('GET', '/items/1'),
    'GET /me（读请求上下文）' => Request::fromArray('GET', '/me'),
    'GET /items/99（业务异常 -> 404）' => Request::fromArray('GET', '/items/99'),
    'POST /items（JSON 自动解析 + 模型校验）' => Request::fromArray(
        'POST',
        '/items',
        ['CONTENT_TYPE' => 'application/json'],
        [],
        [],
        '{"name":"显示器","qty":"3"}'
    ),
    'POST /items（缺必填字段 -> 422）' => Request::fromArray(
        'POST',
        '/items',
        ['CONTENT_TYPE' => 'application/json'],
        [],
        [],
        '{"qty":1}'
    ),
];

foreach ($requests as $label => $request) {
    echo "\n■ {$label}\n";
    $response = $app->handle($request);
    echo "  HTTP {$response->status}  X-Time={$response->headers['X-Time']}\n";
    echo '  ', $response->body(), "\n";
}

echo "\n■ OpenAPI 摘要\n";
$doc = $app->openApi();
foreach ($doc['paths'] as $path => $methods) {
    printf("  %-18s %s\n", $path, implode('/', array_keys($methods)));
}
