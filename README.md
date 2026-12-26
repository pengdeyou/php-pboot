# pboot

[![Packagist](https://img.shields.io/packagist/v/pboot/pboot.svg)](https://packagist.org/packages/pboot/pboot)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

**pboot —— 仿 FastAPI 的 PHP 框架**：属性式路由、依赖注入、模型校验、自动生成 OpenAPI 文档。

用 PHP 8.1+ 属性（attribute）写出 FastAPI 那种「声明即文档」的接口：

```php
use Pboot\Attribute\Get;
use Pboot\Attribute\Post;
use Pboot\Attribute\Depends;
use Pboot\Model;

class Item extends Model
{
    public string $name;          // 必填
    public int $qty = 0;          // 有默认值，可省略
    public ?string $note = null;  // 可空
}

class ItemController
{
    #[Get('/items/{item_id}', summary: '取单个物品')]
    public function item(string $item_id): array
    {
        return ['id' => $item_id];
    }

    #[Post('/items')]
    public function create(Item $item): Item
    {
        return $item;   // 请求体自动按 Item 校验，失败直接返回 422
    }

    #[Get('/items/{item_id}/detail')]
    public function detail(string $item_id, #[Depends(Repo::class)] Repo $repo): array
    {
        return ['id' => $item_id, 'found' => $repo->find($item_id) !== null];
    }
}
```

```php
$app = new Application();
$app->include(ItemController::class);

$response = $app->handle(new Request('GET', '/items/42'));
// HTTP/1.1 200 OK
// {"id":"42"}
```

## 行为规范对齐（Web 层 W01~W25 —— **25/25 全覆盖** ✓）

> 规范原文：`gitee.com/gbolt/gboot-core` 的 `docs/WEB-BEHAVIOR.md`（家族共用同一份 ✓）。

| 条目 | 实现 |
|---|---|
| **W01/W03/W04/W05** | 静态优先于参数 ✓ · 方法不匹配 405 ✓ · 重复路由启动即报错 ✓ · 通配兜底 404 ✓ |
| **W02** | `{name}` 取一段 ✓ `{name:path}` 取剩余全部段 ✓ **字符串转数字失败即 422** ✓ |
| **W06/W07** | 统一外壳（`EnvelopeMiddleware` ✓ 可选 ✓）· 4 位错误码（前 3 位是 HTTP 状态 ✓） |
| **W08/W09** | 内部错误不泄漏细节 ✓ · panic（Error）兜成 500 + `code=5000` ✓ 服务不崩 ✓ |
| **W10** | 五种来源：path / query / **header** / **form** / json ✓（header 与 form 显式声明 ✓ 表单空值不覆盖已有值 ✓） |
| **W11/W12** | required / min / max / pattern / **oneof** / **email** → 422 带字段名 ✓ · 缺省值生效且不覆盖显式值 ✓ |
| **W13/W14/W16** | 后注册的在最外层 ✓ · 中间件能看到 404 ✓ · 排水期 `/ready` → 503 ✓ |
| **W15** | 启动钩子按注册顺序 ✓ 停止钩子按**逆序** ✓ |
| **W17~W20** | OpenAPI 由路由生成 ✓ · SSE 帧格式 ✓ · WebSocket 握手校验 + 帧编解码 ✓ · 静态文件 ETag→304 ✓ Range→206 ✓ 穿越→403 ✓ |
| **W21/W22/W24** | 令牌桶限流 429 ✓ · CORS 预检 204 ✓ · 认证 401 + `code=4010` ✓ |
| **W23** | 客户端断开 → 请求上下文取消 ✓ 下游调用跟着中止 ✓（不是跑到底 ✓） |
| **W25** | 幂等键 `Idempotency-Key` ✓ 同键只执行一次 ✓ 回放带 `Idempotency-Replayed: true` ✓ 按 (方法, 路径, 键) 隔离 ✓ 失败不缓存 ✓ |

## 微服务治理（熔断 / 限流 / 舱壁 / 重试）

`src/Resilience/` ✓ —— 与 Go / Java / Python / Rust **同口径** ✓
（家族规范 `gboot-cloud/docs/RESILIENCE-BEHAVIOR.md` 的 M01~M20 ✓）。

| 组件 | 类 | 关键口径 |
|---|---|---|
| 熔断 | `Pboot\Resilience\Breaker` | **失败率 + 最小调用数**判定 ✓（不是连续失败计数 ✓）· 三态 closed/open/half-open ✓ |
| 限流 | `Pboot\Resilience\Limiter` | 令牌桶 ✓ 按 key 隔离 ✓ 桶数有上限 ✓ |
| 舱壁 | `Pboot\Resilience\Bulkhead` | 并发上限 ✓ 满了直接拒 ✓ 手动 acquire/release ✓ |
| 重试 | `Pboot\Resilience\Retry` | **总尝试次数**（含首次 ✓）· 只重试幂等操作 ✓ 退避递增 ✓ |

```php
use Pboot\Resilience\Breaker;
use Pboot\Resilience\Limiter;

$breaker = new Breaker();            // 50% / 20 次 / 10 秒 / 3 个探针 ✓
if ($breaker->allow()) {
    try {
        $result = callDownstream();
        $breaker->recordSuccess();
    } catch (\Throwable $e) {
        $breaker->recordFailure();
        throw $e;
    }
}
```

## 分布式事务 / 锁（分布式锁 + TCC + Saga）

`src/Distributed/` ✓ —— 与 Go / Java / Python / Rust **同口径** ✓
（家族规范 `gboot-cloud/docs/DISTRIBUTED-BEHAVIOR.md` 的 D01~D20 ✓）。

| 组件 | 类 | 关键口径 |
|---|---|---|
| 分布式锁 | `Pboot\\Distributed\\MemoryLock` | **不可重入** ✓ · TTL 到期自动释放 ✓ · 释放恰好一次 ✓ · `expireLease()` 手动推进租约 ✓ |
| TCC | `Pboot\\Distributed\\Tcc` | Try/Confirm/Cancel ✓ · Cancel 逆序 ✓ · 幂等重放 ✓ · 阶段日志 ✓ |
| Saga | `Pboot\\Distributed\\Saga` | 逆序补偿 ✓ · 补偿不完整报 **partial** ✓ · 补偿幂等 ✓ |
| 事务日志 | `Pboot\\Distributed\\MemoryTxLog` | 每个阶段都记 ✓ · 终态也记 ✓ |

```php
use Pboot\\Distributed\\Tcc;

$tcc = (new Tcc('order'))
    ->participant('stock', $try, $confirm, $cancel)
    ->participant('pay', $try, $confirm, $cancel);

$state = $tcc->execute('tx-1');   // committed / rolled-back ✓
```

## 分布式 ID（雪花算法）

`Pboot\Distributed\Snowflake` ✓ —— 与 Go / Java / PHP / Python **逐位一致** ✓
（家族规范 `gboot-cloud/docs/ID-BEHAVIOR.md` 的 Y01~Y20 ✓）。

| 组件 | 类 | 关键口径 |
|---|---|---|
| 雪花 ID | `Pboot\Distributed\Snowflake` | 1+41+10+12 位分配 ✓ · epoch 2024-01-01 ✓ · **回拨 ≤5 秒沿用上次时间戳** ✓ · >5 秒拒绝生成 ✓ · 反解时间 / 机器号 / 序列号 ✓ |
| 机器号分配 | `Pboot\Distributed\MemoryWorkerIdAllocator` | 同实例稳定 ✓ · 释放可复用 ✓ · 耗尽报错 ✓ |

```php
use Pboot\Distributed\MemoryWorkerIdAllocator;
use Pboot\Distributed\Snowflake;

$allocator = new MemoryWorkerIdAllocator();
$workerId = $allocator->allocate('user-service-1');   // 0~1023 ✓

$snowflake = new Snowflake($workerId);
$id = $snowflake->nextId();              // int ✓
$text = $snowflake->nextIdAsString();    // string ✓ —— JSON 数字在 JS 侧会丢精度 ✓ 建议用字符串 ✓

Snowflake::timestampOf($id);   // 反解时间 ✓
Snowflake::workerIdOf($id);    // 反解机器号 ✓
Snowflake::sequenceOf($id);    // 反解序列号 ✓
```

> ⚠️ **PHP 的 int 是 64 位有符号** ✓ —— ID 落在正数区间 ✓
> 跨语言传递建议用**字符串** ✓。

## 配置中心

`Pboot\Config\ConfigClient` ✓ —— 与 Go / Java / PHP / Python **同语义** ✓
（家族规范 `gboot-cloud/docs/CONFIG-BEHAVIOR.md` 的 X01~X20 ✓）。

| 能力 | 口径 |
|---|---|
| **三层优先级** | 本地 `override` > 远端快照 > 启动默认值 ✓ |
| **本地缓存** | `get()` **只读内存** ✓ —— 不打网络 ✓ |
| **兜底默认值** | 配置中心挂了也能起 ✓ |
| **热更新** | 值**真变了**才通知 ✓ —— `added` / `updated` / `removed` ✓ 带新旧值 ✓ |
| **删除回落** | 远端删键 → 回落默认值 ✓ |
| **拉取失败保留旧快照** | 网络抖动不该把配置清空 ✓ |
| **推送与轮询并存** | `apply()` 直接喂 ✓ `refresh()` 定时拉 ✓ 收敛到同一份快照 ✓ |

```php
use Pboot\Config\ConfigClient;
use Pboot\Config\EtcdConfigCenterSource;

$client = new ConfigClient(
    new EtcdConfigCenterSource('http://127.0.0.1:2379', '/gboot/config'),
    ['app.timeout' => '30'],      // 启动默认值 ✓
    10                             // 轮询间隔（秒 ✓）
);

// 热更新：改配置不用重启 ✓
$client->watch(function (\Pboot\Config\ConfigEvent $event): void {
    echo "配置变了 {$event->key} = {$event->value}\n";
}, ['app.timeout']);

$client->refresh();                              // 拉一次 ✓
$timeout = $client->getOrDefault('app.timeout', '30');   // 只读内存 ✓
```

> 源 ✓：`MappingConfigCenterSource`（内存）· `EnvConfigCenterSource`（环境变量）·
> `NacosConfigCenterSource` · `ConsulConfigCenterSource` · `EtcdConfigCenterSource` ✓
>
> ⚠️ PHP 没有常驻定时器 ✓ —— `start()` 接受一个调度回调 ✓ 由事件循环驱动 ✓
> CLI 短脚本用 `pollOnce()` 手动拉 ✓。


## 链路追踪（W3C Trace Context）

`src/Observe/` ✓ —— 与 Go / Java / Python / Rust **同口径** ✓
（家族规范 `gboot-cloud/docs/TRACE-BEHAVIOR.md` 的 T01~T20 ✓）。

| 组件 | 类 | 关键口径 |
|---|---|---|
| 上下文 | `Pboot\\Observe\\TraceContext` | `traceparent` 解析与格式化 ✓ · 全零非法 ✓ · 版本处理 ✓ |
| baggage | `Pboot\\Observe\\Baggage` | 透传业务上下文 ✓ · 按 key 排序输出 ✓ |
| 段 | `Pboot\\Observe\\Span` | 属性覆盖写 ✓ · 结束后禁写 ✓ · 错误标记 ✓ |
| 追踪器 | `Pboot\\Observe\\Tracer` | 入站提取 ✓ · 采样以入站为准 ✓ · **不采样仍返回段** ✓ |

```php
use Pboot\\Observe\\Tracer;

$tracer = new Tracer('shop');
$span = $tracer->startRequest('GET /order', $_SERVER['HTTP_TRACEPARENT'] ?? null);
$span->attribute('user.id', 'u1');
$tracer->end($span);
```

## FastAPI → pboot 对照

| FastAPI（Python） | pboot（PHP） |
| --- | --- |
| `@app.get("/items/{item_id}")` | `#[Get('/items/{item_id}')]` |
| `Depends()` | `#[Depends(Repo::class)]` 参数属性 |
| `Pydantic BaseModel` | `Pboot\Model`（属性声明 + 类型校验） |
| `HTTPException` | `Pboot\Exception\HttpException` |
| `Request` / `JSONResponse` | `Pboot\Request` / `Pboot\Response` |
| `/openapi.json` | `$app->openApi()` |
| `app.include_router()` | `$app->include(Controller::class)` |
| ASGI app | `Application::handle(Request): Response` |
| `@app.middleware("http")` | `$app->use(fn (Request $r, callable $next) => ...)` |
| `@app.exception_handler(E)` | `$app->exceptionHandler(E::class, fn (Throwable $e, Request $r) => ...)` |
| 请求体自动解析 | `Request::fromGlobals()` 按 Content-Type 自动解码 JSON |
| `@app.get_event_handler()` | `$app->exceptionHandler()` |
| Starlette `Server` / `Worker` | `Pboot\Server\PhpServerRunner` / `SwooleRunner` / `WorkermanRunner` |

## 中间件链

```php
$app->use(function (Request $request, callable $next): Response {
    $start = microtime(true);
    $response = $next($request);
    $response->headers['X-Time'] = sprintf('%.4fms', (microtime(true) - $start) * 1000);
    return $response;
});
```

常驻进程下需要「每请求一个」的服务（比如持有数据库会话的 Service），
用 `Container::scoped()` 注册工厂，每个请求重新创建：

```php
$container->scoped(OrderService::class, fn () => new OrderService(
    $container->get(PbatisSession::class)
));
```

中间件是 `Pboot\Middleware` 接口的实现，也可以直接传闭包（自动适配）。
内置 `Pboot\Middleware\CorsMiddleware`（跨域，含 OPTIONS 预检短路）。

**顺序与 FastAPI / Starlette 一致：最后注册的中间件在最外层、先执行。**
注册 m1、m2、m3 时，请求依次经过 `m3 → m2 → m1 → 路由`，响应再原路返回 `m1 → m2 → m3`。
中间件可以不调用 `$next` 直接短路返回。

## 异常处理器

```php
$app->exceptionHandler(BizException::class, fn (Throwable $e, Request $request) => Response::json(
    ['detail' => $e->getMessage()], 404
));
```

匹配顺序：**精确类型 → 父类 → 接口 → Throwable 兜底**，取最具体的那一个
（注册了 `Throwable` 兜底也不会抢走 `HttpException` 这类更精确的处理器）。

内置默认处理器：`ValidationException` → 422、`HttpException` → 对应状态码。
注册同名处理器即覆盖默认值。

**预期异常与意外异常的分工**（很重要）：

| 类型 | 处理方式 | 例子 |
| --- | --- | --- |
| 预期异常 | 应用内转成响应 | 404 路由不存在、422 校验失败、400 JSON 非法 |
| 意外异常 | **向上抛**，由最外层 `Server` 转成 500 | 数据库异常、TypeError、业务代码 bug |

> 意外异常不在应用内吞掉，是为了让中间件能感知「这次请求失败了」——
> 比如事务中间件才能正确回滚。`Server` 在最外层兜住它们，
> 生产返回通用 500，`$app->debug(true)` 时带异常类型与位置。

## 请求体 JSON 自动解析

```php
$request = Request::fromGlobals();   // 按 Content-Type 自动解析
$response = $app->handle($request);
```

- `application/json`（含 `+json`）→ JSON 解码；格式非法抛 400
- `application/x-www-form-urlencoded` / `multipart/form-data` → 表单解析
- 解析后的内容直接进模型校验（`Item` 之类），失败返回 422

也可以显式构造：`Request::fromArray('POST', '/items', ['CONTENT_TYPE' => 'application/json'], [], [], '{"name":"x"}')`。

## 生产就绪组件

### 鉴权（JWT，零依赖 HS256）

```php
use Pboot\Auth\Jwt;
use Pboot\Middleware\AuthMiddleware;

$token = Jwt::encode(['sub' => '42', 'role' => 'admin'], $secret, ttl: 3600);

$app->use(new AuthMiddleware(secret: $secret));   // 默认必需，缺令牌 → 401
// $app->use(new AuthMiddleware($secret, required: false));  // 可选

// 控制器里取令牌声明
$claims = $request->context()->get('auth');
```

### 限流

```php
$app->use(new RateLimitMiddleware(limit: 60, window: 60));                    // 每 IP 每分钟 60 次
$app->use(new RateLimitMiddleware(limit: 1000, window: 3600, key: 'user_id')); // 按上下文里的键
```

超出返回 **429** 并带 `Retry-After` / `X-RateLimit-*` 响应头。
> 计数存在进程内存里，多 worker / 多机部署请换成共享存储（Redis 的 INCR + EXPIRE）。

### 结构化日志

```php
use Pboot\Log\Logger;
use Pboot\Middleware\LogMiddleware;

$logger = new Logger(level: 'info', stream: 'php://stderr');
$app->use(new LogMiddleware($logger));
```

每请求一条 JSON 行，便于 ELK / Loki 采集：

```json
{"time":"2026-01-01T00:00:00+08:00","level":"info","message":"请求完成",
 "method":"GET","path":"/api/products","status":200,"duration_ms":1.48,"request_id":"3eedff8b…"}
```

### 优雅停机

```php
use Pboot\Server\GracefulShutdown;

$shutdown = new GracefulShutdown();
$shutdown->listen();                                  // SIGTERM / SIGINT
$shutdown->onStop(function () use ($app): void {
    $app->reset();                                    // 清理请求级依赖
});

$shutdown->wait();        // 阻塞等待信号（自带信号分发，20ms 轮询）
$shutdown->shutdown();    // 幂等清理
```

`wait(?float $timeout)` 超时返回 `false`（不代表停机）；`requestStop(int $signal)` 可主动触发停机；
`onSignal()` 注册各信号的回调。Swoole 运行器在 master 进程用 `Swoole\Process::signal()`
捕获 SIGTERM / SIGINT → `$server->shutdown()` 停止收新请求、给 worker 30 秒收尾，
`start()` 返回后执行最终清理；Workerman 运行器内置 `WorkerStop` / `WorkerExit` 钩子。

### 异常与中间件的协作

异常在**最外层**统一转换成响应，所以中间件抛出的 `HttpException`（401 / 429 等）
也会变成对应状态的响应；同时异常是**穿过**中间件链之后才转换的，
所以事务中间件仍能在中间看到异常并正确回滚。

完整示例见 `examples/production.php`。

## 路由组与子路由

对应 FastAPI 的 `APIRouter`：带前缀与标签的一组路由。

```php
use Pboot\ApiRouter;

$api = new ApiRouter(prefix: '/api/v1', tags: ['商品']);

$api->get('/items', [ItemController::class, 'index'], summary: '列表');
$api->post('/items', [ItemController::class, 'create']);

$app->includeRouter($api);
```

也支持闭包写法（Laravel 风格）：

```php
$app->group('/admin', function (ApiRouter $router): void {
    $router->get('/stats', [AdminController::class, 'stats']);
}, ['管理']);
```

路由组可以互相嵌套（前缀叠加、标签合并），分组内的路由同样享有
路径参数、模型校验、依赖注入与 OpenAPI 文档。

## 请求上下文（Context）

存放「本次请求特有」的数据：当前用户、追踪 ID、语言、租户……
由中间件写入，控制器与依赖读取。

```php
// 中间件里写
$app->use(function (Request $request, callable $next): Response {
    $request->context()->set('user_id', $auth->currentUserId());
    return $next($request);
});

// 控制器里读
#[Get('/me')]
public function me(Request $request): array {
    return ['user_id' => $request->context()->get('user_id')];
}
```

每个请求一个 `Context` 实例（挂在 `Request` 上），
因此在 Swoole / Workerman 这类常驻进程里也不会串数据。

内置 `Pboot\Middleware\RequestIdMiddleware`：分配（或沿用上游的）追踪 ID，
写进上下文并回写到响应头。

## 数据库集成（pbatis）

pboot 本身不依赖任何 ORM，数据库能力通过可选集成提供：

```bash
composer require pbatis/pbatis
```

```php
use Pboot\Integration\PbatisSession;
use Pboot\Integration\TransactionMiddleware;

// 1) 每请求一个 Session（请求级依赖）
$app->container()->setScoped(
    PbatisSession::class,
    PbatisSession::fromEngine($pbatisEngine)
);

// 2) 事务中间件：正常提交，异常或 5xx 回滚
$app->use(new TransactionMiddleware($app->container()->get(PbatisSession::class)));

// 3) 控制器里直接注入
#[Get('/users')]
public function users(#[Depends(PbatisSession::class)] PbatisSession $db): array {
    return $db->all(User::class);          // 直接返回数组
}

#[Get('/users/{id}')]
public function user(int $id, #[Depends(PbatisSession::class)] PbatisSession $db): array {
    return $db->one(User::class, $id) ?? Response::json(['detail' => '未找到'], 404);
}
```

> pbatis 的实体实现了 `JsonSerializable`（`Model::toArray()`），
> 所以也可以直接把实体当响应体返回：
> `return $db->session()->get(User::class, $id);`

> 没装 pbatis 时，只有在真正调用 `PbatisSession::fromEngine()` 时才会报错，
> 不会影响框架其它部分。

## 参数解析规则

与 FastAPI 一致，按顺序判定：

1. 标了 `#[Depends]` → 从容器解析依赖
2. 类型是 `Pboot\Request` → 注入请求对象
3. 参数名命中路径模板 `{name}` → 取路径参数并按类型提示转换
4. 类型是 `Pboot\Model` 子类 → 用请求体构造并校验（失败返回 422）
5. 其余标量参数 → 取查询参数

## 校验

### 字段级约束（Field）

```php
use Pboot\Attribute\Field;

class Product extends Model
{
    #[Field(minLength: 2, maxLength: 20, description: '商品名称')]
    public string $name;

    #[Field(ge: 0, le: 1000)]
    public int $qty = 0;

    #[Field(pattern: '/^\d{4}$/')]
    public ?string $code = null;

    #[Field(minItems: 1, maxItems: 5)]
    public array $tags = [];
}
```

| 约束 | 适用 | 错误 type |
| --- | --- | --- |
| `minLength` / `maxLength` | 字符串 | `string_too_short` / `string_too_long` |
| `ge` / `gt` / `le` / `lt` | 数字 | `greater_than_equal` / `greater_than` / `less_than_equal` / `less_than` |
| `pattern` | 字符串（正则） | `string_pattern_mismatch` |
| `minItems` / `maxItems` | 数组 | `too_short` / `too_long` |

### 嵌套模型

模型属性可以是另一个模型，会**递归校验**，错误定位到具体层级：

```php
class Order extends Model
{
    public string $id;
    public Product $product;   // 嵌套校验

    /** @var array<int, OrderItem> */  // 数组元素也会逐个转成模型并递归校验
    public array $items = [];
}
```

数组元素的错误会定位到下标，例如 `["body","items","1","product"]`。

校验失败返回 FastAPI 风格的错误体：

```json
{"detail":[{"loc":["body","product","name"],"msg":"String should have at least 2 characters","type":"string_too_short"}]}
```

类型本身也带宽松转换（数字字符串转数字、`"true"`/`"1"` 转布尔）。

## OpenAPI 与 Swagger UI

`$app->openApi()` 输出 OpenAPI 3.1 文档：路径、方法、摘要、分组来自路由属性，
**请求体/响应体的 schema 与字段约束也从模型推导**（文档与实际校验规则一致）。

```php
$app->includeOpenApiRoutes();   // GET /openapi.json 与 GET /docs
```

`/docs` 直接出 Swagger UI 页面（静态资源走 CDN，可换成自托管路径）：

```php
$app->swaggerUi(cdnUrl: '/static/swagger-ui');
```

生成的 schema 片段：

```json
{
  "Product": {
    "type": "object",
    "properties": {
      "name": {"type": "string", "minLength": 2, "maxLength": 20, "description": "商品名称"},
      "qty":  {"type": "integer", "minimum": 0, "maximum": 1000}
    },
    "required": ["name"]
  }
}
```

## 运行与部署

### PHP 内置服务器（开发）

```bash
php -S 127.0.0.1:8080 -t public public/index.php
```

`public/index.php` 是标准前置控制器：组装应用 → `Server::run()` 写回响应。

### Swoole（协程高并发）

```php
$app = new Application();
$app->include(ItemController::class);

(new SwooleRunner(host: '0.0.0.0', port: 9501, workers: 8))->serve($app);
```

### Workerman（事件驱动）

```php
(new WorkermanRunner(listen: 'http://0.0.0.0:8080', workers: 8))->serve($app);
```

> Swoole 需要 `ext-swoole`，Workerman 需要 `composer require workerman/workerman`；
> 缺依赖时会抛出明确的 `RuntimeException`，不会静默降级。

### 常驻进程下的状态隔离（重要）

Swoole / Workerman 是**常驻进程**，容器里的实例会被所有请求共享。
带状态的依赖（数据库连接、请求上下文）必须注册为**请求级**：

```php
$app->container()->setScoped(Pool::class, new Pool());   // 每请求一个
$app->container()->set(Logger::class, new Logger());      // 进程级共享
```

运行器会在每个请求结束后调用 `$app->reset()` 清理请求级实例。

### 调试模式

```php
$app->debug(true);   // 未捕获异常带上类型与位置；生产环境保持关闭
```

## 测试工具（TestClient）

不用起真实 HTTP 服务，直接向应用发请求：

```php
use Pboot\Testing\TestClient;

$client = new TestClient($app);

$client->get('/items/1')
    ->assertStatus(200)
    ->assertJson(['id' => 1])
    ->assertJsonPath('name', '手机');

$client->postJson('/items', ['name' => '显示器', 'qty' => 2])
    ->assertStatus(201);

$client->get('/items', ['keyword' => '手机'])
    ->assertSee('手机');
```

可用方法：`get` `post` `postJson` `putJson` `patchJson` `delete` `request`，
以及 `withHeader()` / `withQuery()` 设置默认头与查询参数。

断言失败会抛出 `Pboot\Testing\AssertionFailed`，信息里带实际状态码与响应体。
在 PHPUnit 里链式断言同样计入断言数（不会报 risky）。

## 命令行脚手架

```bash
composer global require pboot/pboot     # 或直接用 vendor/bin/pboot
vendor/bin/pboot new myapp
```

生成的项目开箱即用：

```
myapp/
  composer.json
  public/index.php          前置控制器（含 CORS 与文档路由）
  src/Controller/ItemController.php
  README.md
  .gitignore
```

```bash
cd myapp
composer install
composer serve        # http://127.0.0.1:8080
```

## 静态分析

内置 PHPStan 配置（level 5，当前零错误）：

```bash
composer analyse
```

Workerman 是可选依赖，`stubs/workerman.php` 提供了最小签名，
让分析器与 IDE 在没装 Workerman 时也能正常工作。

## 性能

设计原则：**启动期做完所有准备工作，请求期零反射、零重复编译**。

| 优化点 | 做法 |
| --- | --- |
| 参数元数据 | 路由登记时预编译成数组（类型、来源、默认值），请求期不再反射方法签名 |
| 路由正则 | 路径模板编译一次后进程级缓存 |
| 模型字段 | 字段类型/可空性/默认值按类缓存 |
| 反射类 | `ReflectionClass` 进程级缓存 |
| 中间件链 | 只构建一次；注册新中间件才重建 |

基准（PHP 8.3，30,000 次迭代）：

```
  直接调用控制器（上限基线）      3,031,170 req/s    0.33 µs/次
  完整分发（路由+参数解析）          63,946 req/s   15.64 µs/次
  完整分发 + 模型校验               38,309 req/s   26.10 µs/次
  完整分发 + 2 个中间件              44,131 req/s   22.66 µs/次
```

> 优化前后对比：完整分发从 **27,556 req/s** 提升到 **63,946 req/s**（约 2.3 倍），
> 收益全部来自「把反射和编译从请求期挪到启动期」。

```bash
php benchmarks/bench.php 30000
```

## 目录结构

```
src/
  Application.php          应用：登记控制器、分发请求、装配依赖、异常处理
  Router.php               路由表与路径模板匹配
  Route.php                运行期路由
  Request.php / Response.php / Json.php
  Model.php                数据模型（类型声明 + 校验）
  Container.php            依赖容器
  Middleware.php           中间件接口
  Middleware/              FunctionMiddleware、CorsMiddleware
  ApiRouter.php            路由组（前缀 + 标签，可嵌套）
  Auth/Jwt.php             JWT（HS256，零依赖）
  Log/Logger.php           结构化日志（JSON 行）
  Attribute/               路由属性、Depends、Field（字段约束）
  Middleware/              Auth、RateLimit、Log、RequestId、Cors、Function
  Exception/               HttpException、ValidationException
  OpenApi/Generator.php    OpenAPI 3.1 生成器
  Server.php               前置控制器：取请求 → 分发 → 写响应
  ResponseEmitter.php      响应写出（状态行 / 响应头 / 响应体）
  Server/                  运行器抽象 + PHP 内置服务器 / Swoole / Workerman
  Context.php              请求上下文（每请求一个）
  Integration/             PbatisSession、TransactionMiddleware（可选的数据库集成）
  Testing/                 TestClient、TestResponse（测试客户端）
  Console/                 ScaffoldCommand（项目脚手架）
bin/pboot                  命令行入口
public/index.php           标准前置控制器
examples/demo.php          中间件 + 异常处理 + JSON 解析演示
examples/production.php    鉴权 + 限流 + 日志 + 优雅停机
benchmarks/bench.php       性能基准
```

## 开发

```bash
composer install
composer test
composer analyse
php examples/demo.php        # 中间件 / 异常处理 / JSON 解析演示
php benchmarks/bench.php     # 性能基准
php -S 127.0.0.1:8080 -t public public/index.php   # 起服务
```

## 许可

MIT
