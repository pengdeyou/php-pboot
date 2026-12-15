<?php

/**
 * hboot 性能基准。
 *
 * <p>运行：{@code php benchmarks/bench.php [迭代次数]}</p>
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Hboot\Application;
use Hboot\Attribute\Get;
use Hboot\Attribute\Post;
use Hboot\Model;
use Hboot\Request;

final class BenchItem extends Model
{
    public string $name;
    public int $qty = 0;
}

final class BenchController
{
    #[Get('/items/{item_id}')]
    public function item(int $item_id): array
    {
        return ['id' => $item_id];
    }

    #[Post('/items')]
    public function create(BenchItem $item): array
    {
        return $item->toArray();
    }
}

$iterations = (int) ($argv[1] ?? 50000);

/** 跑一轮，返回耗时（秒）。 */
function bench(string $label, int $iterations, callable $fn): void
{
    $fn(); // 预热
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; $i++) {
        $fn();
    }
    $elapsed = (hrtime(true) - $start) / 1e9;
    $rps = $iterations / $elapsed;

    printf(
        "  %-34s %8.2f ms  %10s req/s  %6.2f µs/次\n",
        $label,
        $elapsed * 1000,
        number_format($rps, 0),
        $elapsed / $iterations * 1e6
    );
}

$app = new Application();
$app->include(BenchController::class);

$controller = new BenchController();
$pathRequest = Request::fromArray('GET', '/items/42');
$bodyRequest = Request::fromArray(
    'POST',
    '/items',
    ['CONTENT_TYPE' => 'application/json'],
    [],
    [],
    '{"name":"手机","qty":3}'
);

echo "hboot 性能基准（迭代 {$iterations} 次）\n";

bench('直接调用控制器（上限基线）', $iterations, static function () use ($controller): void {
    $controller->item(42);
});

bench('完整分发（路由+参数解析）', $iterations, static function () use ($app, $pathRequest): void {
    $app->handle($pathRequest);
});

bench('完整分发 + 模型校验', $iterations, static function () use ($app, $bodyRequest): void {
    $app->handle($bodyRequest);
});

$appWithMiddleware = new Application();
$appWithMiddleware->include(BenchController::class);
$appWithMiddleware->use(static fn (Request $r, callable $next) => $next($r));
$appWithMiddleware->use(static function (Request $r, callable $next) {
    $response = $next($r);
    $response->headers['X-Bench'] = '1';
    return $response;
});

bench('完整分发 + 2 个中间件', $iterations, static function () use ($appWithMiddleware, $pathRequest): void {
    $appWithMiddleware->handle($pathRequest);
});

echo "\n注：参数元数据、路由正则、模型字段、反射类均在首次调用后缓存，请求期零反射。\n";
