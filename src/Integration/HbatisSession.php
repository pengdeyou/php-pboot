<?php

declare(strict_types=1);

namespace Hboot\Integration;

/**
 * hbatis 会话提供者。
 *
 * <p>把 <a href="https://packagist.org/packages/hbatis/hbatis">hbatis ORM</a> 的
 * {@code Session} 接进 hboot：<b>每个请求一个会话</b>，配合
 * {@see TransactionMiddleware} 自动提交 / 回滚。</p>
 *
 * <pre>{@code
 * // 1) 装上 hbatis
 * // composer require hbatis/hbatis
 *
 * // 2) 注册为「请求级」依赖（每请求一个 Session）
 * $app->container()->setScoped(
 *     HbatisSession::class,
 *     HbatisSession::fromEngine($hbatisEngine)
 * );
 *
 * // 3) 事务中间件
 * $app->use(new TransactionMiddleware($app->container()->get(HbatisSession::class)));
 *
 * // 4) 控制器里直接注入
 * #[Get('/users')]
 * public function users(#[Depends(HbatisSession::class)] HbatisSession $db): array {
 *     return $db->session()->query(User::class)->all();
 * }
 * }</pre>
 *
 * <p>hboot 本身不依赖 hbatis（弱类型引用 + 运行时检查），没装 hbatis 时
 * 只有在真正调用时才会报错。</p>
 */
final class HbatisSession
{
    /** @var \Closure(): object */
    private \Closure $factory;

    private ?object $session = null;

    /**
     * @param callable(): object $factory 创建 hbatis Session 的工厂
     */
    public function __construct(callable $factory)
    {
        $this->factory = \Closure::fromCallable($factory);
    }

    /**
     * 用 hbatis 的 Engine 构造。
     *
     * @param object $engine hbatis 的 {@code Hbatis\Engine}
     * @throws \RuntimeException 没装 hbatis 时
     */
    public static function fromEngine(object $engine): self
    {
        if (!class_exists('Hbatis\\Orm\\SessionFactory')) {
            throw new \RuntimeException(
                'HbatisSession 需要 hbatis/hbatis（composer require hbatis/hbatis）'
            );
        }
        return new self(static function () use ($engine): object {
            /** @var callable $factory */
            $factory = ['Hbatis\\Orm\\SessionFactory', 'of'];
            $sessionFactory = $factory($engine);
            return $sessionFactory->open_session();
        });
    }

    /**
     * 取当前会话（不存在则创建）。
     */
    public function session(): object
    {
        if ($this->session === null) {
            $this->session = ($this->factory)();
        }
        return $this->session;
    }

    /** 开启事务。 */
    public function begin(): void
    {
        $this->session()->begin();
    }

    /** 提交事务。 */
    public function commit(): void
    {
        $this->session()->commit();
    }

    /** 回滚事务。 */
    public function rollback(): void
    {
        $this->session()->rollback();
    }

    /** 是否在事务中。 */
    public function inTransaction(): bool
    {
        return (bool) $this->session()->inTransaction();
    }

    /**
     * 查询全部实体并转成数组（适合直接作为响应体）。
     *
     * @param class-string $entityClass 实体类名
     * @return array<int, array<string, mixed>>
     */
    public function all(string $entityClass): array
    {
        $entities = $this->session()->query($entityClass)->all();
        return array_map(
            static fn (object $entity): array => method_exists($entity, 'toArray')
                ? $entity->toArray()
                : (array) $entity,
            $entities
        );
    }

    /**
     * 查询单个实体并转成数组。
     *
     * @param class-string $entityClass 实体类名
     * @param mixed $id 主键
     * @return array<string, mixed>|null
     */
    public function one(string $entityClass, mixed $id): ?array
    {
        $entity = $this->session()->get($entityClass, $id);
        if ($entity === null) {
            return null;
        }
        return method_exists($entity, 'toArray') ? $entity->toArray() : (array) $entity;
    }

    /**
     * 计数。
     *
     * @param class-string $entityClass 实体类名
     */
    public function count(string $entityClass): int
    {
        return $this->session()->query($entityClass)->count();
    }

    /** 关闭会话。 */
    public function close(): void
    {
        $this->session?->close();
        $this->session = null;
    }
}
