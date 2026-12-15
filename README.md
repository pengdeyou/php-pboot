# hboot

[![Packagist](https://img.shields.io/packagist/v/hboot/hboot.svg)](https://packagist.org/packages/hboot/hboot)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

**hboot —— 仿 FastAPI 的 PHP 框架**：属性式路由、依赖注入、模型校验、自动生成 OpenAPI 文档。

用 PHP 8.1+ 属性（attribute）写出 FastAPI 那种「声明即文档」的接口：

```php
use Hboot\Attribute\Get;
use Hboot\Attribute\Post;
use Hboot\Attribute\Depends;
use Hboot\Model;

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

## FastAPI → hboot 对照

| FastAPI（Python） | hboot（PHP） |
| --- | --- |
| `@app.get("/items/{item_id}")` | `#[Get('/items/{item_id}')]` |
| `Depends()` | `#[Depends(Repo::class)]` 参数属性 |
| `Pydantic BaseModel` | `Hboot\Model`（属性声明 + 类型校验） |
| `HTTPException` | `Hboot\Exception\HttpException` |
| `Request` / `JSONResponse` | `Hboot\Request` / `Hboot\Response` |
| `/openapi.json` | `$app->openApi()` |
| `app.include_router()` | `$app->include(Controller::class)` |
| ASGI app | `Application::handle(Request): Response` |
| `@app.middleware("http")` | `$app->use(fn (Request $r, callable $next) => ...)` |
| `@app.exception_handler(E)` | `$app->exceptionHandler(E::class, fn (Throwable $e, Request $r) => ...)` |
| 请求体自动解析 | `Request::fromGlobals()` 按 Content-Type 自动解码 JSON |

## 中间件链

```php
$app->use(function (Request $request, callable $next): Response {
    $start = microtime(true);
    $response = $next($request);
    $response->headers['X-Time'] = sprintf('%.4fms', (microtime(true) - $start) * 1000);
    return $response;
});
```

中间件是 `Hboot\Middleware` 接口的实现，也可以直接传闭包（自动适配）。
内置 `Hboot\Middleware\CorsMiddleware`（跨域，含 OPTIONS 预检短路）。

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

内置默认处理器：`ValidationException` → 422、`HttpException` → 对应状态码、其它 → 500。
注册同名处理器即覆盖默认值。

## 请求体 JSON 自动解析

```php
$request = Request::fromGlobals();   // 按 Content-Type 自动解析
$response = $app->handle($request);
```

- `application/json`（含 `+json`）→ JSON 解码；格式非法抛 400
- `application/x-www-form-urlencoded` / `multipart/form-data` → 表单解析
- 解析后的内容直接进模型校验（`Item` 之类），失败返回 422

也可以显式构造：`Request::fromArray('POST', '/items', ['CONTENT_TYPE' => 'application/json'], [], [], '{"name":"x"}')`。

## 参数解析规则

与 FastAPI 一致，按顺序判定：

1. 标了 `#[Depends]` → 从容器解析依赖
2. 类型是 `Hboot\Request` → 注入请求对象
3. 参数名命中路径模板 `{name}` → 取路径参数并按类型提示转换
4. 类型是 `Hboot\Model` 子类 → 用请求体构造并校验（失败返回 422）
5. 其余标量参数 → 取查询参数

## 校验

`Model` 的字段校验带类型转换（数字字符串转数字、`"true"`/`"1"` 转布尔），
校验失败返回 FastAPI 风格��错误体：

```json
{"detail":[{"loc":["body","name"],"msg":"field required","type":"value_error"}]}
```

## OpenAPI

`$app->openApi()` 输出 OpenAPI 3.1 文档，路径、方法、摘要、分组都来自路由属性。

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
  Attribute/               路由属性、Depends
  Exception/               HttpException、ValidationException
  OpenApi/Generator.php    OpenAPI 3.1 生成器
examples/demo.php          中间件 + 异常处理 + JSON 解析演示
```

## 开发

```bash
composer install
composer test
php examples/demo.php   # 中间件 / 异常处理 / JSON 解析演示
```

## 许可

MIT
