<?php

declare(strict_types=1);

namespace Hboot;

/**
 * 依赖容器。
 *
 * <p>对应 FastAPI 的依赖注入：按类型解析控制器与依赖类的实例，
 * 支持构造器自动装配与单例注册。</p>
 */
final class Container
{
    /** @var array<string, object> 已注册的实例 */
    private array $instances = [];

    /**
     * @param array<string, object> $instances 单例实例
     */
    public function __construct(array $instances = [])
    {
        foreach ($instances as $class => $instance) {
            $this->instances[$class] = $instance;
        }
    }

    /** 注册单例。 */
    public function set(string $class, object $instance): self
    {
        $this->instances[$class] = $instance;
        return $this;
    }

    /** 是否已注册。 */
    public function has(string $class): bool
    {
        return isset($this->instances[$class]);
    }

    /** 解析实例（未注册则按构造器自动装配）。 */
    public function get(string $class): object
    {
        if (isset($this->instances[$class])) {
            return $this->instances[$class];
        }
        if (!class_exists($class)) {
            throw new \RuntimeException("无法解析依赖：类 {$class} 不存在");
        }

        $reflection = new \ReflectionClass($class);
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
