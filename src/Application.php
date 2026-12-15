<?php

declare(strict_types=1);

namespace Hboot;

use Hboot\Attribute\Depends;
use Hboot\Attribute\Route as RouteAttribute;
use Hboot\Exception\HttpException;
use Hboot\Exception\ValidationException;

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

    public function __construct(?Container $container = null)
    {
        $this->router = new Router();
        $this->container = $container ?? new Container();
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
                ));
            }
        }

        return $this;
    }

    /**
     * 分发请求。
     *
     * @throws HttpException 路由不存在或方法不匹配
     */
    public function handle(Request $request): Response
    {
        $matched = $this->router->match($request->method, $request->path);
        if ($matched === null) {
            throw new HttpException(404, 'Not Found');
        }

        [$route, $pathParams] = $matched;

        try {
            $result = ($route->handler)(...$this->resolveArguments($route, $request, $pathParams));
        } catch (ValidationException $e) {
            return Response::json($e->detail(), 422);
        } catch (HttpException $e) {
            return Response::json($e->detail(), $e->statusCode);
        }

        if ($result instanceof Response) {
            return $result;
        }
        if ($result instanceof \JsonSerializable) {
            return Response::json($result->jsonSerialize());
        }
        return Response::json($result);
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
        $reflection = new \ReflectionMethod($route->controller, $route->action);
        $args = [];

        foreach ($reflection->getParameters() as $parameter) {
            $type = $parameter->getType();
            $typeName = $type instanceof \ReflectionNamedType ? $type->getName() : null;
            $paramName = $parameter->getName();

            // 1) 依赖注入
            $depends = $parameter->getAttributes(Depends::class)[0] ?? null;
            if ($depends !== null) {
                /** @var Depends $depends */
                $dependsInstance = $depends->newInstance();
                $target = $dependsInstance->target ?? $typeName;
                if ($target === null) {
                    throw new \RuntimeException("参数 \${$paramName} 缺少依赖类型");
                }
                $args[] = $this->container->get($target);
                continue;
            }

            // 2) 请求对象
            if ($typeName === Request::class) {
                $args[] = $request;
                continue;
            }

            // 3) 路径参数
            if (array_key_exists($paramName, $pathParams)) {
                $args[] = $this->cast($pathParams[$paramName], $typeName);
                continue;
            }

            // 4) 请求体模型
            if ($typeName !== null && is_subclass_of($typeName, Model::class)) {
                $args[] = $typeName::fromArray($request->body);
                continue;
            }

            // 5) 查询参数
            if ($typeName === null || $type->allowsNull()) {
                $args[] = $request->queryParam($paramName);
                continue;
            }

            $raw = $request->queryParam($paramName);
            if ($raw === null) {
                if ($parameter->isDefaultValueAvailable()) {
                    $args[] = $parameter->getDefaultValue();
                    continue;
                }
                if ($type->allowsNull()) {
                    $args[] = null;
                    continue;
                }
                throw new ValidationException([$paramName => 'field required']);
            }
            $args[] = $this->cast($raw, $typeName);
        }

        return $args;
    }

    /** 标量类型转换（路径/查询参数）。 */
    private function cast(mixed $value, ?string $typeName): mixed
    {
        return match ($typeName) {
            'int' => (int) $value,
            'float' => (float) $value,
            'bool' => in_array($value, ['1', 'true', 'on', 'yes'], true),
            'string' => (string) $value,
            default => $value,
        };
    }

    /** OpenAPI 3.1 文档。 */
    public function openApi(): array
    {
        return (new OpenApi\Generator($this->router))->generate();
    }
}
