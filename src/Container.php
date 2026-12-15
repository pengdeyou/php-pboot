<?php

declare(strict_types=1);

namespace Pboot;

/**
 * 依赖容器。
 *
 * <p>对应 FastAPI 的依赖注入：按类型解析控制器与依赖类的实例，
 * 支持构造器自动装配与单例注册。</p>
 */
final class Container
{
    /** @var array<string, object> 全局单例 */
    private array $instances = [];

    /** @var array<string, object> 请求级实例（每请求结束后清理） */
    private array $scoped = [];

    /** @var array<class-string, \ReflectionClass> 反射类缓存（进程级） */
    private static array $reflections = [];

    /** @var array<class-string, callable> 请求级工厂（每次请求重新创建） */
    private array $factories = [];

    /**
     * @param array<string, object> $instances 单例实例
     */
    public function __construct(array $instances = [])
    {
        foreach ($instances as $class => $instance) {
            $this->instances[$class] = $instance;
        }
    }

    /**
     * 注册全局单例（进程内共享）。
     */
    public function set(string $class, object $instance): self
    {
        $this->instances[$class] = $instance;
        unset($this->scoped[$class]);
        return $this;
    }

    /**
     * 注册请求级实例。
     *
     * <p>常驻进程（Swoole / Workerman）下，同一个实例会被所有请求共享 ——
     * 数据库连接这类带状态的依赖必须用这种方式：每个请求一个，请求结束即释放。
     * {@see flushScoped()} 由运行器在每个请求后调用。</p>
     */
    public function setScoped(string $class, object $instance): self
    {
        $this->scoped[$class] = $instance;
        return $this;
    }

    /**
     * 注册请求级工厂。
     *
     * <p>每个请求用工厂新建一个实例（请求结束后丢弃）。
     * 适合持有请求级状态的服务，比如包着数据库会话的 Service：</p>
     *
     * <pre>{@code
     * $container->scoped(OrderService::class, fn () => new OrderService($container->get(PbatisSession::class)));
     * }</pre>
     */
    public function scoped(string $class, callable $factory): self
    {
        $this->factories[$class] = $factory;
        unset($this->scoped[$class]);
        return $this;
    }

    /** 清理所有请求级实例。 */
    public function flushScoped(): void
    {
        $this->scoped = [];
    }

    /** 已注册（含请求级）。 */
    public function has(string $class): bool
    {
        return isset($this->instances[$class])
            || isset($this->scoped[$class])
            || isset($this->factories[$class]);
    }

    /** 解析实例（未注册则按构造器自动装配）。 */
    public function get(string $class): object
    {
        if (isset($this->scoped[$class])) {
            return $this->scoped[$class];
        }
        if (isset($this->instances[$class])) {
            return $this->instances[$class];
        }
        if (isset($this->factories[$class])) {
            $factory = $this->factories[$class];
            return $this->scoped[$class] = $factory();
        }
        if (!class_exists($class)) {
            throw new \RuntimeException("无法解析依赖：类 {$class} 不存在");
        }

        $reflection = self::$reflections[$class] ??= new \ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            $instance = $reflection->newInstance();
            $this->instances[$class] = $instance;
            return $instance;
        }

        $args = [];
        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                $args[] = $this->get($type->getName());
                continue;
            }
            if ($parameter->isDefaultValueAvailable()) {
                $args[] = $parameter->getDefaultValue();
                continue;
            }
            throw new \RuntimeException("无法解析依赖：{$class} 的参数 \${$parameter->getName()} 无法自动装配");
        }

        $instance = $reflection->newInstanceArgs($args);
        $this->instances[$class] = $instance;
        return $instance;
    }
}
