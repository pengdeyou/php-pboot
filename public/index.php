<?php

/**
 * hboot 前置控制器（front controller）。
 *
 * <p>用法：</p>
 * <pre>
 * php -S 127.0.0.1:8080 -t public public/index.php
 * </pre>
 *
 * <p>把控制器换成你自己的即可。</p>
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Hboot\Application;
use Hboot\Attribute\Delete;
use Hboot\Attribute\Get;
use Hboot\Attribute\Post;
use Hboot\Middleware\CorsMiddleware;
use Hboot\Model;
use Hboot\Response;
use Hboot\Server;

/** 数据模型。 */
final class Item extends Model
{
    public string $name;
    public int $qty = 0;
}

/** 示例控制器。 */
final class ItemController
{
    /** @var array<int, array{id:int,name:string,qty:int}> */
    private array $items = [
        ['id' => 1, 'name' => '手机', 'qty' => 10],
        ['id' => 2, 'name' => '键盘', 'qty' => 5],
    ];

    #[Get('/')]
    public function index(): array
    {
        return ['service' => 'hboot', 'version' => '0.3.0', 'routes' => ['GET /', 'GET /items', 'POST /items']];
    }

    #[Get('/items')]
    public function list(): array
    {
        return $this->items;
    }

    #[Post('/items')]
    public function create(Item $item): Response
    {
        $created = ['id' => count($this->items) + 1, 'name' => $item->name, 'qty' => $item->qty];
        $this->items[] = $created;
        return Response::json($created, 201);
    }
}

// ---- 组装应用 ----

$app = new Application();
$app->use(new CorsMiddleware());
$app->include(ItemController::class);
$app->includeOpenApiRoutes();   // GET /openapi.json 与 GET /docs

(new Server($app, debug: true))->run();
