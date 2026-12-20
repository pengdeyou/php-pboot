<?php

declare(strict_types=1);

namespace Pboot;

/**
 * 请求上下文。
 *
 * <p>存放「本次请求特有」的数据：当前用户、追踪 ID、语言、租户……，
 * 由中间件写入、控制器与依赖读取。</p>
 *
 * <p>对应 FastAPI 的 {@code request.state}、Laravel 的容器绑定。</p>
 *
 * <pre>{@code
 * // 中间件里写
 * $request->context()->set('user_id', 42);
 *
 * // 控制器里读
 * $userId = $request->context()->get('user_id');
 * }</pre>
 *
 * <p>每个请求一个实例（挂在 {@see Request} 上），因此在 Swoole / Workerman
 * 这类常驻进程里也不会串数据。</p>
 */
final class Context
{
    /** @var array<string, mixed> */
    private array $items = [];

    /** @var bool 是否已被取消（客户端断开 ✓ 行为规范 W23 ✓） */
    private bool $cancelled = false;

    /**
     * 写入。
     */
    public function set(string $key, mixed $value): self
    {
        $this->items[$key] = $value;
        return $this;
    }

    /**
     * 读取。
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->items[$key] ?? $default;
    }

    /** 是否存在。 */
    public function has(string $key): bool
    {
        return array_key_exists($key, $this->items);
    }

    /** 删除。 */
    public function remove(string $key): self
    {
        unset($this->items[$key]);
        return $this;
    }

    /** 全部内容。 */
    public function all(): array
    {
        return $this->items;
    }

    /** 清空。 */
    public function clear(): self
    {
        $this->items = [];
        return $this;
    }

    /**
     * 标记取消（行为规范 W23 ✓ —— 客户端断开 ✓）。
     *
     * <p>取消后**下游调用应当跟着中止** ✓ —— 而不是继续跑到底 ✓
     * （数据库查询 / HTTP 调用白跑一遍 ✗ 资源就浪费了 ✗）。</p>
     */
    public function cancel(): self
    {
        $this->cancelled = true;
        return $this;
    }

    /** 是否已取消（行为规范 W23 ✓）。 */
    public function isCancelled(): bool
    {
        return $this->cancelled;
    }

    /**
     * 已取消就抛异常（下游组件开工前先问一句 ✓）。
     *
     * @throws \Pboot\Exception\RequestCancelledException 上下文已取消 ✓
     */
    public function throwIfCancelled(): void
    {
        if ($this->cancelled) {
            throw new \Pboot\Exception\RequestCancelledException();
        }
    }
}
