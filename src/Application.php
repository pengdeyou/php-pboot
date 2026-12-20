<?php

declare(strict_types=1);

namespace Pboot;

use Pboot\Attribute\Depends;
use Pboot\Attribute\Form as FormAttribute;
use Pboot\Attribute\Header as HeaderAttribute;
use Pboot\Attribute\Route as RouteAttribute;
use Pboot\Exception\HttpException;
use Pboot\Exception\ValidationException;
use Pboot\Middleware\FunctionMiddleware;
use Pboot\Request;
use Pboot\Response;
use Pboot\Route;

/**
 * 应用。
 *
 * <p>对应 FastAPI 的 {@code FastAPI()}：登记控制器、分发请求、装配依赖、
 * 校验模型、产出 OpenAPI 文档。</p>
 *
 * <pre>{@code
 * $app = new Application();
 * $app->include(ItemController::class);
 * $response = $app->handle(new Request('GET', '/items/1'));
 * }</pre>
 */
final class Application
{
    private Router $router;
    private Container $container;

    /** @var bool 是否处于排水期（收到停机信号后、真正停机前） */
    private bool $draining = false;

    /** @var float 排水期秒数 */
    private float $drainSeconds = 3.0;

    /** @var Middleware[] 中间件链 */
    private array $middlewares = [];

    /** @var array<class-string, callable> 异常处理器 */
    private array $exceptionHandlers = [];

    /** 调试模式：未捕获异常返回细节而非通用 500。 */
    private bool $debug = false;

    /** 编译好的中间件链（注册中间件时失效重建）。 */
    private ?\Closure $chain = null;

    /** @var array<int, callable> 启动钩子（按注册顺序执行 ✓ 行为规范 W15 ✓） */
    private array $startHooks = [];

    /** @var array<int, callable> 停止钩子（按**逆序**执行 ✓ 行为规范 W15 ✓） */
    private array $stopHooks = [];

    public function __construct(?Container $container = null)
    {
        $this->router = new Router();
        $this->container = $container ?? new Container();

        // 默认异常处理器：用户注册同名处理器即覆盖
        //
        // 注意：**只兜「预期内的」异常**（404 / 422 这类业务响应）。
        // 意外异常（TypeError、数据库异常…）一律向上抛，
        // 由最外层的 Server 转成 500 —— 这样中间件（例如事务中间件）
        // 才能感知「这次请求失败了」，从而正确回滚。
        $this->exceptionHandler(
            ValidationException::class,
            static function (\Throwable $e, Request $request): Response {
                /** @var ValidationException $e */
                return Response::json($e->detail(), 422);
            }
        );
        $this->exceptionHandler(
            HttpException::class,
            static function (\Throwable $e, Request $request): Response {
                /** @var HttpException $e */
                return Response::json(
                    $e->detail(),
                    HttpException::statusFromCode($e->statusCode)
                );
            }
        );
    }

    /** 路由器。 */
    public function router(): Router
    {
        return $this->router;
    }

    /** 容器。 */
    public function container(): Container
    {
        return $this->container;
    }

    /**
     * 注册中间件。
     *
     * <p>调用闭包会被适配成 {@see \Pbatis\Middleware\FunctionMiddleware}。</p>
     *
     * <p><b>顺序</b>：与 FastAPI / Starlette 一致 —— <b>最后注册的中间件在最外层、先执行</b>。
     * 注册 m1、m2、m3 时，请求依次经过 m3 → m2 → m1 → 路由，响应再原路返回 m1 → m2 → m3。</p>
     */
    public function use(Middleware|callable $middleware): self
    {
        if (!$middleware instanceof Middleware) {
            $middleware = new FunctionMiddleware($middleware);
        }
        $this->middlewares[] = $middleware;
        $this->chain = null; // 中间件变了，链要重建
        return $this;
    }

    /**
     * 以装饰器形式注册中间件（FastAPI 风格）。
     *
     * <pre>{@code
     * $app->middleware(function (Request $request, callable $next): Response {
     *     return $next($request);
     * });
     * }</pre>
     */
    public function middleware(callable $handler): self
    {
        return $this->use($handler);
    }

    /**
     * 挂载一个 API 路由组。
     *
     * <p>对应 FastAPI 的 {@code app.include_router(router)}。</p>
     */
    public function includeRouter(ApiRouter $router): self
    {
        foreach ($router->pending() as $pending) {
            [$class, $action] = $pending['handler'];
            $instance = $this->container->get($class);

            $this->router->add(new Route(
                $pending['path'],
                $pending['methods'],
                $this->buildHandler($class, $action, $instance),
                $class,
                $action,
                $pending['summary'],
                $pending['tags'],
                $pending['extra'],
                self::describeParameters(new \ReflectionMethod($class, $action)),
                self::describeReturnType(new \ReflectionMethod($class, $action)),
            ));
        }
        return $this;
    }

    /**
     * 用闭包定义一组路由（Laravel 风格）。
     *
     * <pre>{@code
     * $app->group('/admin', function (ApiRouter $router): void {
     *     $router->get('/stats', [AdminController::class, 'stats']);
     * });
     * }</pre>
     */
    public function group(string $prefix, callable $definition, array $tags = []): self
    {
        $router = new ApiRouter($prefix, $tags);
        $definition($router);
        return $this->includeRouter($router);
    }

    /**
     * 构造处理器闭包（反射参数元数据在登记时算好）。
     */
    private function buildHandler(string $class, string $action, object $instance): \Closure
    {
        $method = new \ReflectionMethod($class, $action);
        $closure = $method->getClosure($instance);

        // 参数由 resolveArguments() 解析后传入，这里原样转发
        return function (...$args) use ($closure, $method): mixed {
            return $closure(...array_slice($args, 0, $method->getNumberOfParameters()));
        };
    }

    /**
     * 注册异常处理器。
     *
     * <p>按异常类型精确匹配，其次匹配父类；{@code Throwable} 可作兜底处理器。</p>
     *
     * @param class-string $exceptionClass
     * @param callable(\Throwable, Request): Response $handler
     */
    public function exceptionHandler(string $exceptionClass, callable $handler): self
    {
        $this->exceptionHandlers[$exceptionClass] = $handler;
        return $this;
    }

    /** 已注册的异常处理器。 */
    public function exceptionHandlers(): array
    {
        return $this->exceptionHandlers;
    }

    /**
     * 登记控制器：扫描类方法上的路由属性。
     *
     * @param class-string $controller
     */
    public function include(string $controller): self
    {
        $reflection = new \ReflectionClass($controller);
        $instance = $this->container->get($controller);

        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            foreach ($method->getAttributes(RouteAttribute::class, \ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
                /** @var RouteAttribute $routeAttribute */
                $routeAttribute = $attribute->newInstance();
                $this->router->add(new Route(
                    $routeAttribute->path,
                    $routeAttribute->methods,
                    $method->getClosure($instance),
                    $controller,
                    $method->getName(),
                    $routeAttribute->summary,
                    $routeAttribute->tags,
                    $routeAttribute->extra,
                    self::describeParameters($method),
                    self::describeReturnType($method),
                ));
            }
        }

        return $this;
    }

    /**
     * 开启/关闭调试模式。
     *
     * <p>调试模式下，未捕获异常会带上异常类型与位置；生产环境请保持关闭。</p>
     */
    public function debug(bool $debug = true): self
    {
        $this->debug = $debug;
        return $this;
    }

    /** 是否调试模式。 */
    /**
     * 进入排水期（行为规范 W16）。
     *
     * <p>收到停机信号后**先**进入排水：{@see /ready} 返回 503，
     * 让负载均衡把流量摘走，**再**真正停机。
     * 直接断连接会让在途请求被硬切 ✗ —— 排水期就是给它们留的窗口 ✓。</p>
     *
     * @param float $seconds 排水秒数（默认 3 秒 ✓）
     */
    public function drain(float $seconds = 3.0): void
    {
        $this->draining = true;
        $this->drainSeconds = $seconds;
    }

    /** 是否处于排水期。 */
    public function isDraining(): bool
    {
        return $this->draining;
    }

    /** 排水期秒数。 */
    public function drainSeconds(): float
    {
        return $this->drainSeconds;
    }

    /**
     * 注册内置的健康 / 就绪路由（行为规范 W16）。
     *
     * <p>{@see /health} 是**存活**探针（进程还在吗 ✓）；
     * {@see /ready} 是**就绪**探针（能接流量吗 ✓）——
     * 排水期它返回 503 ✓ 让负载均衡先摘流量 ✓。</p>
     */
    public function registerHealthRoutes(string $prefix = ''): self
    {
        $health = $prefix . '/health';
        $ready = $prefix . '/ready';

        $this->router->add(new Route(
            $health,
            ['GET'],
            static fn (): Response => Response::json(['status' => 'ok']),
            self::class,
            'health'
        ));

        $this->router->add(new Route(
            $ready,
            ['GET'],
            function (): Response {
                if ($this->draining) {
                    return Response::json(['status' => 'draining'], 503);
                }
                return Response::json(['status' => 'ready']);
            },
            self::class,
            'ready'
        ));

        return $this;
    }

    public function isDebug(): bool
    {
        return $this->debug;
    }

    /**
     * 注册启动钩子（行为规范 W15 ✓）。
     *
     * <p>启动钩子按**注册顺序**执行 ✓（先注册的先跑 ✓）；
     * 停止钩子按**逆序**执行 ✓（后注册的先停 ✓ —— 后开的资源先关 ✓）。</p>
     *
     * @param callable(self): void $hook 钩子 ✓
     */
    public function onStart(callable $hook): self
    {
        $this->startHooks[] = $hook;
        return $this;
    }

    /**
     * 注册停止钩子（行为规范 W15 ✓ —— 逆序执行 ✓）。
     *
     * @param callable(self): void $hook 钩子 ✓
     */
    public function onStop(callable $hook): self
    {
        $this->stopHooks[] = $hook;
        return $this;
    }

    /**
     * 执行启动钩子（按注册顺序 ✓）。
     */
    public function start(): void
    {
        foreach ($this->startHooks as $hook) {
            $hook($this);
        }
    }

    /**
     * 执行停止钩子（按**逆序** ✓）。
     */
    public function stop(): void
    {
        foreach (array_reverse($this->stopHooks) as $hook) {
            $hook($this);
        }
    }

    /**
     * 重置请求级状态。
     *
     * <p>常驻进程（Swoole / Workerman）在每个请求结束后调用，
     * 清理容器里的请求级依赖，避免带状态的实例被后续请求复用。</p>
     */
    public function reset(): void
    {
        $this->container->flushScoped();
    }

    /**
     * 便捷入口：从超全局变量取请求并分发（含请求体解析失败的处理）。
     *
     * <p>JSON 解析失败发生在 {@see Request::fromGlobals()} 阶段、{@see handle()} 之前，
     * 这里统一兜住并交给异常处理器，转成 400 响应。</p>
     */
    public function handleGlobals(): Response
    {
        try {
            $request = Request::fromGlobals();
        } catch (\Throwable $e) {
            $handler = $this->resolveExceptionHandler($e);
            if ($handler === null) {
                throw $e;
            }
            return $handler($e, new Request('GET', '/'));
        }
        return $this->handle($request);
    }

    /**
     * 分发请求（走中间件链）。
     *
     * <p>中间件在异常处理之外层：也就是说中间件能看到已被转换成响应的异常结果。</p>
     */
    public function handle(Request $request): Response
    {
        $chain = $this->chain ??= $this->buildChain();

        // 行为规范 W23 ✓：客户端断开 → 请求上下文被取消 ✓
        // → 处理器里的下游调用跟着取消 ✓（而不是继续跑到底 ✓）
        if ($request->isDisconnected()) {
            $request->context()->cancel();
        }

        try {
            return $chain($request);
        } catch (\Throwable $e) {
            // 异常在最外层统一处理：中间件抛出的 HttpException（401 / 429 等）
            // 也会变成对应状态的响应；而意外异常继续上抛给 Server。
            // 注意：异常是「穿过」中间件链后才在这里转换的，
            // 所以事务中间件仍能在中间看到异常并正确回滚。
            $handler = $this->resolveExceptionHandler($e);
            if ($handler === null) {
                throw $e;
            }
            return $handler($e, $request);
        }
    }

    /**
     * 构建中间件链。
     *
     * <p>最后注册的中间件在最外层：按注册顺序逐层包裹。</p>
     */
    private function buildChain(): \Closure
    {
        $chain = fn (Request $req): Response => $this->dispatch($req);
        foreach ($this->middlewares as $middleware) {
            $next = $chain;
            $chain = fn (Request $req): Response => $middleware->handle($req, $next);
        }
        return $chain;
    }

    /**
     * 路由分发 + 异常处理（异常处理在中间件链内层）。
     *
     * @throws HttpException 路由不存在或方法不匹配（未被异常处理器捕获时）
     */
    private function dispatch(Request $request): Response
    {
        return $this->route($request);
    }

    /**
     * 用已注册的异常处理器处理一个异常。
     *
     * <p>供 {@see Server} 在「请求构造阶段」出错时使用
     * （此时还没进路由，异常不在分发链路里）。</p>
     *
     * @throws \Throwable 没有匹配的处理器时原样抛出
     */
    public function handleException(\Throwable $e, Request $request): Response
    {
        $handler = $this->resolveExceptionHandler($e);
        if ($handler === null) {
            throw $e;
        }
        return $handler($e, $request);
    }

    /**
     * 查找异常处理器：精确类型 → 父类 → 接口 → Throwable 兜底。
     *
     * <p>取<b>最具体</b>的那个：注册了 {@code Throwable} 兜底也不抢走
     * {@code HttpException} 这类更精确的处理器。</p>
     *
     * @return callable(\Throwable, Request): Response|null
     */
    private function resolveExceptionHandler(\Throwable $e): ?callable
    {
        if (isset($this->exceptionHandlers[$e::class])) {
            return $this->exceptionHandlers[$e::class];
        }
        foreach (class_parents($e) as $parent) {
            if (isset($this->exceptionHandlers[$parent])) {
                return $this->exceptionHandlers[$parent];
            }
        }
        foreach (class_implements($e) as $interface) {
            if (isset($this->exceptionHandlers[$interface])) {
                return $this->exceptionHandlers[$interface];
            }
        }
        return null;
    }

    /**
     * 路由匹配与调用。
     *
     * @throws HttpException 路由不存在或方法不匹配
     */
    private function route(Request $request): Response
    {
        $matched = $this->router->match($request->method, $request->path);
        if ($matched === null) {
            throw new HttpException(404, 'Not Found');
        }

        [$route, $pathParams] = $matched;

        $result = ($route->handler)(...$this->resolveArguments($route, $request, $pathParams));

        if ($result instanceof Response) {
            return $result;
        }
        if ($result instanceof \JsonSerializable) {
            return Response::json($result->jsonSerialize());
        }
        return Response::json($result);
    }

    /**
     * 返回类型（用于 OpenAPI 响应 schema）。
     */
    private static function describeReturnType(\ReflectionMethod $method): ?string
    {
        $type = $method->getReturnType();
        return $type instanceof \ReflectionNamedType ? $type->getName() : null;
    }

    /**
     * 预编译控制器方法的参数元数据。
     *
     * <p>路由登记时算一次，请求期直接用数组，省掉每请求的反射开销。</p>
     *
     * @return array<int, array<string, mixed>>
     */
    private static function describeParameters(\ReflectionMethod $method): array
    {
        $descriptors = [];

        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();
            $typeName = $type instanceof \ReflectionNamedType ? $type->getName() : null;
            $depends = $parameter->getAttributes(Depends::class)[0] ?? null;

            $kind = 'query';
            $dependsClass = null;
            $sourceName = null;
            if ($depends !== null) {
                /** @var \ReflectionAttribute<Depends> $depends */
                $dependsInstance = $depends->newInstance();
                $kind = 'depends';
                $dependsClass = $dependsInstance->target ?? $typeName;
            } elseif ($typeName === Request::class) {
                $kind = 'request';
            } elseif ($typeName !== null && is_subclass_of($typeName, Model::class)) {
                $kind = 'model';
            } else {
                // 行为规范 W10 ✓：五种来源 —— path / query / header / form / json
                // header 与 form 必须显式声明 ✓（靠参数名猜不出来 ✓）
                $header = $parameter->getAttributes(HeaderAttribute::class)[0] ?? null;
                $form = $parameter->getAttributes(FormAttribute::class)[0] ?? null;
                if ($header !== null) {
                    /** @var \ReflectionAttribute<HeaderAttribute> $header */
                    $kind = 'header';
                    $sourceName = $header->newInstance()->name ?? $parameter->getName();
                } elseif ($form !== null) {
                    /** @var \ReflectionAttribute<FormAttribute> $form */
                    $kind = 'form';
                    $sourceName = $form->newInstance()->name ?? $parameter->getName();
                } elseif ($typeName === 'array' || $typeName === 'iterable') {
                    // array / iterable 参数视为请求体（对应 FastAPI 的 dict / list 体参数）
                    $kind = 'body';
                }
            }

            $descriptors[] = [
                'name' => $parameter->getName(),
                'type' => $typeName,
                'kind' => $kind,
                'depends' => $dependsClass,
                'sourceName' => $sourceName,
                'nullable' => $type === null || $type->allowsNull(),
                'hasDefault' => $parameter->isDefaultValueAvailable(),
                'default' => $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null,
            ];
        }

        return $descriptors;
    }

    /**
     * 解析控制器方法的参数。
     *
     * <p>规则（与 FastAPI 对齐）：</p>
     * <ul>
     *   <li>参数名命中路径参数 → 取路径参数并按类型转换</li>
     *   <li>参数标了 {@see Depends} → 从容器解析</li>
     *   <li>参数类型是 {@see Model} 子类 → 用请求体构造并校验</li>
     *   <li>参数类型是 {@see Request} → 注入请求</li>
     *   <li>其余标量参数 → 取查询参数</li>
     * </ul>
     *
     * @param array<string, string> $pathParams
     * @return array<int, mixed>
     */
    private function resolveArguments(Route $route, Request $request, array $pathParams): array
    {
        $args = [];

        // 参数元数据在路由登记时已预编译，这里不做任何反射
        foreach ($route->params as $param) {
            $paramName = $param['name'];
            $typeName = $param['type'];

            switch ($param['kind']) {
                case 'depends':
                    $target = $param['depends'];
                    if ($target === null) {
                        throw new \RuntimeException("参数 \${$paramName} 缺少依赖类型");
                    }
                    $args[] = $this->container->get($target);
                    continue 2;

                case 'request':
                    $args[] = $request;
                    continue 2;

                case 'model':
                    /** @var class-string<Model> $typeName */
                    // 行为规范 W10 ✓：非 JSON（表单）的空值字段**不覆盖**已有值 ✓
                    // → 剔掉空串后交给模型，模型走「有默认值」分支 ✓
                    $data = $request->isJson
                        ? $request->body
                        : array_filter($request->body, static fn (mixed $v): bool => $v !== '');
                    $args[] = $typeName::fromArray($data);
                    continue 2;

                case 'body':
                    $args[] = $request->body;
                    continue 2;

                case 'header':
                    // 行为规范 W10 ✓：请求头来源 ✓（大小写不敏感 ✓）
                    $raw = $request->header($param['sourceName'] ?? $paramName);
                    if ($raw === null) {
                        if ($param['hasDefault']) {
                            $args[] = $param['default'];
                            continue 2;
                        }
                        if ($param['nullable']) {
                            $args[] = null;
                            continue 2;
                        }
                        throw new ValidationException([[
                            'loc' => ['header', $param['sourceName'] ?? $paramName],
                            'msg' => 'field required',
                            'type' => 'missing',
                        ]]);
                    }
                    $args[] = $this->cast($raw, $typeName, 'header', $param['sourceName'] ?? $paramName);
                    continue 2;

                case 'form':
                    // 行为规范 W10 ✓：表单来源 ✓
                    $raw = $request->formParam($param['sourceName'] ?? $paramName);
                    if ($raw === null) {
                        if ($param['hasDefault']) {
                            $args[] = $param['default'];
                            continue 2;
                        }
                        if ($param['nullable']) {
                            $args[] = null;
                            continue 2;
                        }
                        throw new ValidationException([[
                            'loc' => ['body', $param['sourceName'] ?? $paramName],
                            'msg' => 'field required',
                            'type' => 'missing',
                        ]]);
                    }
                    $args[] = $this->cast($raw, $typeName, 'body', $param['sourceName'] ?? $paramName);
                    continue 2;

                default:
                    // 路径参数优先，其次查询参数
                    if (array_key_exists($paramName, $pathParams)) {
                        $args[] = $this->cast($pathParams[$paramName], $typeName, 'path', $paramName);
                        continue 2;
                    }

                    $raw = $request->queryParams[$paramName] ?? null;
                    if ($raw === null) {
                        if ($param['hasDefault']) {
                            $args[] = $param['default'];
                            continue 2;
                        }
                        if ($param['nullable']) {
                            $args[] = null;
                            continue 2;
                        }
                        throw new ValidationException([[
                            'loc' => ['query', $paramName],
                            'msg' => 'field required',
                            'type' => 'missing',
                        ]]);
                    }
                    $args[] = $this->cast($raw, $typeName, 'query', $paramName);
                    continue 2;
            }
        }

        return $args;
    }

    /**
     * 标量类型转换（路径 / 查询 / 头 / 表单参数）。
     *
     * <p>行为规范 W02 ✓：**转换失败即 422** ✓ —— 静默转成 0 会让脏数据一路流下去 ✓
     * （`/items/abc` 变成 id=0 ✗ 比报错糟得多 ✓）。</p>
     *
     * @param string $source 来源（path / query / header / body ✓ —— 错误定位用 ✓）
     * @param string $field 字段名 ✓
     */
    private function cast(mixed $value, ?string $typeName, string $source = 'query', string $field = ''): mixed
    {
        $invalid = static function (string $msg) use ($source, $field): never {
            throw new ValidationException([[
                'loc' => [$source, $field],
                'msg' => $msg,
                'type' => 'value_error',
            ]]);
        };

        return match ($typeName) {
            'int' => is_int($value)
                ? $value
                : (is_string($value) && preg_match('/^-?\d+$/', $value) === 1
                    ? (int) $value
                    : $invalid('Input should be a valid integer')),
            'float' => is_float($value) || is_int($value)
                ? (float) $value
                : (is_string($value) && is_numeric($value)
                    ? (float) $value
                    : $invalid('Input should be a valid number')),
            'bool' => is_bool($value)
                ? $value
                : (in_array($value, ['1', 'true', 'on', 'yes'], true)
                    ? true
                    : (in_array($value, ['0', 'false', 'off', 'no'], true)
                        ? false
                        : $invalid('Input should be a valid boolean'))),
            'string' => (string) $value,
            default => $value,
        };
    }

    /** OpenAPI 3.1 文档。 */
    public function openApi(): array
    {
        return (new OpenApi\Generator($this->router))->generate();
    }

    /**
     * Swagger UI 页面 HTML。
     *
     * @param string $specUrl 文档地址
     * @param string $title 页面标题
     * @param string $cdnUrl Swagger UI 静态资源地址（可换成自托管路径）
     */
    public function swaggerUi(
        string $specUrl = '/openapi.json',
        string $title = 'pboot API',
        string $cdnUrl = 'https://cdn.jsdelivr.net/npm/swagger-ui-dist@5',
    ): string {
        return (new OpenApi\SwaggerUi($specUrl, $title, $cdnUrl))->render();
    }

    /**
     * 注册文档路由：{@code GET /openapi.json} 与 {@code GET /docs}。
     *
     * <p>对应 FastAPI 的默认行为（{@code /docs} 与 {@code /openapi.json}）。</p>
     */
    public function includeOpenApiRoutes(string $specPath = '/openapi.json', string $docsPath = '/docs'): self
    {
        $this->router->add(new Route(
            $specPath,
            ['GET'],
            fn (): Response => Response::json($this->openApi()),
            self::class,
            'openApiJson'
        ));
        $this->router->add(new Route(
            $docsPath,
            ['GET'],
            fn (): Response => Response::text($this->swaggerUi($specPath), 200, [
                'Content-Type' => 'text/html; charset=utf-8',
            ]),
            self::class,
            'swaggerUi'
        ));
        return $this;
    }
}
