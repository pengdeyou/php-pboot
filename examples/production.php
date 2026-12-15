<?php

/**
 * hboot 生产配置演示：鉴权 + 限流 + 日志 + 优雅停机。
 *
 * <p>运行：{@code php examples/production.php}</p>
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Hboot\Auth\Jwt;
use Hboot\Application;
use Hboot\Attribute\Get;
use Hboot\Attribute\Post;
use Hboot\Log\Logger;
use Hboot\Middleware\AuthMiddleware;
use Hboot\Middleware\LogMiddleware;
use Hboot\Middleware\RateLimitMiddleware;
use Hboot\Middleware\RequestIdMiddleware;
use Hboot\Request;
use Hboot\Response;
use Hboot\Server\GracefulShutdown;

const SECRET = 'demo-secret-key';

/** 业务模型。 */
final class Product extends Hboot\Model
{
    #[Hboot\Attribute\Field(minLength: 2, maxLength: 50)]
    public string $name;

    #[Hboot\Attribute\Field(ge: 0, le: 9999)]
    public int $price = 0;
}

/** 控制器。 */
final class ProductController
{
    /** @var array<int, array{id:int,name:string,price:int}> */
    private array $products = [
        ['id' => 1, 'name' => '手机', 'price' => 5999],
        ['id' => 2, 'name' => '键盘', 'price' => 299],
    ];

    #[Get('/api/products', summary: '商品列表')]
    public function index(): array
    {
        return $this->products;
    }

    #[Get('/api/products/{id}', summary: '单个商品')]
    public function item(int $id): array
    {
        foreach ($this->products as $product) {
            if ($product['id'] === $id) {
                return $product;
            }
        }
        return ['id' => $id, 'name' => '未找到', 'price' => 0];
    }

    #[Post('/api/products', summary: '新建商品')]
    public function create(Product $product): Response
    {
        $created = ['id' => count($this->products) + 1, 'name' => $product->name, 'price' => $product->price];
        $this->products[] = $created;
        return Response::json($created, 201);
    }
}

// ---- 组装生产配置 ----

$logger = new Logger(level: 'debug');

$app = new Application();
$app->use(new RequestIdMiddleware());                       // 追踪 ID
$app->use(new LogMiddleware($logger));                     // 访问日志
$app->use(new RateLimitMiddleware(limit: 3, window: 60));   // 每 IP 每分钟 3 次
$app->use(new AuthMiddleware(SECRET, required: false));    // 令牌可选（演示用）
$app->include(ProductController::class);

// ---- 优雅停机 ----

$shutdown = new GracefulShutdown();
$shutdown->listen();
$shutdown->onStop(function () use ($logger): void {
    $logger->info('服务正在优雅停机');
});

// ---- 发请求 ----

$token = Jwt::encode(['sub' => '42', 'role' => 'admin'], SECRET, ttl: 3600);

// 用闭包惰性构造：非法 JSON 在「构造请求」阶段就会抛，得放进 try 里
$requests = [
    '无令牌（鉴权可选 → 放行）' => static fn (): Request => new Request('GET', '/api/products'),
    '带令牌' => static fn (): Request => new Request('GET', '/api/products/1', headers: ['Authorization' => 'Bearer ' . $token]),
    '非法 JSON（构造阶段就失败）' => static fn (): Request => Request::fromArray(
        'POST',
        '/api/products',
        ['CONTENT_TYPE' => 'application/json'],
        [],
        [],
        '{bad'
    ),
    '校验失败（price 超上限）' => static fn (): Request => Request::fromArray(
        'POST',
        '/api/products',
        ['CONTENT_TYPE' => 'application/json'],
        [],
        [],
        '{"name":"显示器","price":99999}'
    ),
];

foreach ($requests as $label => $makeRequest) {
    echo "\n■ {$label}\n";

    try {
        $response = $app->handle($makeRequest());
    } catch (\Throwable $e) {
        // 请求构造阶段就失败（如非法 JSON）——生产环境由 Server 兜住，这里演示同样的处理
        $response = $app->handleException($e, new Request('POST', '/api/products'));
    }
    printf("  HTTP %d | %s\n", $response->status, $response->body());
    if (isset($response->headers['X-Request-Id'])) {
        printf("  X-Request-Id: %s\n", $response->headers['X-Request-Id']);
    }
    if (isset($response->headers['X-RateLimit-Remaining'])) {
        printf("  剩余配额: %s\n", $response->headers['X-RateLimit-Remaining']);
    }
}

echo "\n■ 访问日志（结构化 JSON）\n";
