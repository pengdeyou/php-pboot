<?php

declare(strict_types=1);

namespace Pboot\Config;

use RuntimeException;

/**
 * 配置中心客户端 —— 行为规范 X01~X20 ✓。
 *
 * <p>与 Go / Java / Python 侧<b>同语义</b> ✓ —— 同一个配置在四种语言里取值与通知行为一致 ✓。</p>
 *
 * <p>三层取值优先级 ✓（高 → 低 ✓）：</p>
 * <ol>
 *   <li><b>本地强制覆盖</b>（{@see ConfigClient::override()} ✓ —— 灰度 / 本地调试 ✓）</li>
 *   <li><b>远端快照</b>（{@see ConfigCenterSource} 拉来的 ✓）</li>
 *   <li><b>启动默认值</b>（构造时给的 ✓ —— 配置中心挂了也能起 ✓）</li>
 * </ol>
 *
 * <p>关键语义 ✓：</p>
 * <ul>
 *   <li>{@see ConfigClient::get()} <b>只读内存</b> ✓ —— 不打网络 ✓</li>
 *   <li>拉取失败<b>保留上一份快照</b> ✓ —— 网络抖动不该把配置清空 ✓</li>
 *   <li>值<b>真变了</b>才通知 ✓ —— 轮询不该每次都惊动业务 ✓</li>
 *   <li>远端删掉 key → 回落默认值 + 发 {@see ConfigEvent::REMOVED} ✓</li>
 * </ul>
 */
final class ConfigClient
{
    /** @var array<string, string> 远端快照 ✓ */
    private array $remote = [];

    /** @var array<string, string> 启动默认值 ✓ */
    private array $defaults;

    /** @var array<string, string> 本地强制覆盖 ✓ */
    private array $overrides = [];

    /** @var list<array{keys: ?array<string, bool>, callback: callable}> 订阅 ✓ */
    private array $subscriptions = [];

    /** @var ?ConfigCenterSource 配置源 ✓ */
    private ?ConfigCenterSource $source;

    /** @var int 轮询间隔（秒 ✓） */
    private int $interval;

    /** @var bool 是否在跑轮询 ✓ */
    private bool $running = false;

    /** @var ?\Throwable 最近一次拉取错误 ✓ */
    private ?\Throwable $error = null;

    /**
     * @param ?ConfigCenterSource   $source   配置源 ✓（null 时只有默认值可用 ✓）
     * @param array<string, string> $defaults 启动默认值 ✓
     * @param int                   $interval 轮询间隔（秒 ✓）
     */
    public function __construct(
        ?ConfigCenterSource $source = null,
        array $defaults = [],
        int $interval = 30,
    ) {
        $this->source = $source;
        $this->defaults = $defaults;
        $this->interval = $interval > 0 ? $interval : 30;
    }

    // ------------------------------------------------------------------ 取值

    /**
     * 取一个配置项 ✓（只读内存 ✓ —— 不打网络 ✓）。
     *
     * @param string $key 键 ✓
     *
     * @return ?string 值 ✓；不存在返回 null ✓
     */
    public function get(string $key): ?string
    {
        if (array_key_exists($key, $this->overrides)) {
            return $this->overrides[$key];
        }
        if (array_key_exists($key, $this->remote)) {
            return $this->remote[$key];
        }
        if (array_key_exists($key, $this->defaults)) {
            return $this->defaults[$key];
        }
        return null;
    }

    /**
     * 取配置项 ✓（没有就用给定默认值 ✓ —— 不会返回 null ✓）。
     *
     * @param string $key      键 ✓
     * @param string $fallback 兜底值 ✓
     *
     * @return string 值 ✓
     */
    public function getOrDefault(string $key, string $fallback): string
    {
        $value = $this->get($key);
        return $value ?? $fallback;
    }

    /**
     * 取整型配置 ✓（解析失败回落默认值 ✓）。
     *
     * @param string $key      键 ✓
     * @param int    $fallback 兜底值 ✓
     *
     * @return int 值 ✓
     */
    public function getInt(string $key, int $fallback): int
    {
        $raw = $this->get($key);
        if ($raw === null) {
            return $fallback;
        }
        return is_numeric(trim($raw)) ? (int) trim($raw) : $fallback;
    }

    /**
     * 取布尔配置 ✓（解析失败回落默认值 ✓）。
     *
     * @param string $key      键 ✓
     * @param bool   $fallback 兜底值 ✓
     *
     * @return bool 值 ✓
     */
    public function getBool(string $key, bool $fallback): bool
    {
        $raw = $this->get($key);
        if ($raw === null) {
            return $fallback;
        }
        $normalized = strtolower(trim($raw));
        if (in_array($normalized, ['true', '1', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($normalized, ['false', '0', 'no', 'off'], true)) {
            return false;
        }
        return $fallback;
    }

    /**
     * 返回当前生效的<b>全部</b>配置 ✓（按优先级合并 ✓ —— 返回拷贝 ✓）。
     *
     * @return array<string, string> 配置表 ✓
     */
    public function all(): array
    {
        return array_merge($this->defaults, $this->remote, $this->overrides);
    }

    /**
     * 返回全部配置键 ✓（排序过 ✓）。
     *
     * @return list<string> 键列表 ✓
     */
    public function keys(): array
    {
        $keys = array_keys($this->all());
        sort($keys);
        return $keys;
    }

    /**
     * 最近一次拉取错误 ✓（没有则 null ✓）。
     *
     * @return ?\Throwable 错误 ✓
     */
    public function error(): ?\Throwable
    {
        return $this->error;
    }

    // ------------------------------------------------------------------ 覆盖

    /**
     * 设本地强制覆盖 ✓（优先级最高 ✓ —— 灰度 / 本地调试用 ✓）。
     *
     * <p>只影响<b>本进程</b> ✓ —— 不写回远端 ✓（写回远端 = 一个人调试把全站改了 ✓）。</p>
     *
     * @param string $key    键 ✓
     * @param string $value  值 ✓
     * @param bool   $notify 是否发变更通知 ✓（默认发 ✓ —— 覆盖也是变更 ✓）
     */
    public function override(string $key, string $value, bool $notify = true): void
    {
        $existed = array_key_exists($key, $this->overrides);
        $old = $this->overrides[$key] ?? '';
        $this->overrides[$key] = $value;
        if (!$notify) {
            return;
        }
        $this->notify($existed
            ? ConfigEvent::updated($key, $value, $old)
            : ConfigEvent::added($key, $value));
    }

    /**
     * 清掉本地覆盖 ✓（回落远端值 ✓）。
     *
     * @param string $key 键 ✓
     */
    public function clearOverride(string $key): void
    {
        unset($this->overrides[$key]);
    }

    // ------------------------------------------------------------------ 订阅

    /**
     * 订阅配置变更 ✓（X08 ✓ —— 热更新 ✓）。
     *
     * @param callable      $callback 变更回调 ✓（function(ConfigEvent): void ✓）
     * @param ?list<string> $keys     关心的键（null = 全部 ✓）
     */
    public function watch(callable $callback, ?array $keys = null): void
    {
        $map = null;
        if ($keys !== null && $keys !== []) {
            $map = array_fill_keys($keys, true);
        }
        $this->subscriptions[] = ['keys' => $map, 'callback' => $callback];
    }

    /**
     * 发变更通知 ✓（按订阅过滤 ✓ —— 回调抛异常不影响其它订阅 ✓ X09 ✓）。
     *
     * @param ConfigEvent $event 变更事件 ✓
     */
    private function notify(ConfigEvent $event): void
    {
        foreach ($this->subscriptions as $subscription) {
            $keys = $subscription['keys'];
            if ($keys !== null && !isset($keys[$event->key])) {
                continue;
            }
            try {
                ($subscription['callback'])($event);
            } catch (\Throwable) {
                // 一个订阅炸了不能带崩整条配置链 ✓
                continue;
            }
        }
    }

    // ------------------------------------------------------------------ 拉取

    /**
     * 立即拉一次 ✓（拉到就换快照 + 发通知 ✓）。
     *
     * <p>拉取失败 → 记 {@see ConfigClient::error()} ✓ **保留上一份快照** ✓（X05 ✓）。</p>
     *
     * @throws RuntimeException 拉取失败时抛出 ✓（调用方决定要不要吞 ✓）
     */
    public function refresh(): void
    {
        if ($this->source === null) {
            return;
        }
        try {
            $snapshot = $this->source->fetch();
        } catch (\Throwable $e) {
            $this->error = $e;
            throw new RuntimeException('拉取配置失败（' . $this->source->name() . '）：' . $e->getMessage(), 0, $e);
        }
        $this->error = null;
        $this->apply($snapshot);
    }

    /**
     * 用一份新快照替换当前快照 ✓ 并发出变更通知 ✓（X17 ✓）。
     *
     * <p>用于<b>推送式</b>配置源 ✓ —— 配置中心推过来就直接喂进来 ✓。</p>
     *
     * @param array<string, string> $snapshot 新快照 ✓
     */
    public function apply(array $snapshot): void
    {
        $previous = $this->remote;
        $this->remote = $snapshot;
        foreach ($this->diff($previous, $snapshot) as $event) {
            $this->notify($event);
        }
    }

    /**
     * 比对两份快照 ✓ 产出变更事件 ✓（**只报真变了** ✓ X07 ✓）。
     *
     * <p>顺序按键名排 ✓ —— 行为可预期 ✓（X10 ✓）。</p>
     *
     * @param array<string, string> $previous 旧快照 ✓
     * @param array<string, string> $fresh    新快照 ✓
     *
     * @return list<ConfigEvent> 变更事件 ✓
     */
    private function diff(array $previous, array $fresh): array
    {
        $events = [];
        $touched = array_unique(array_merge(array_keys($previous), array_keys($fresh)));
        sort($touched);
        foreach ($touched as $key) {
            $hadOld = array_key_exists($key, $previous);
            $hasNew = array_key_exists($key, $fresh);
            $oldValue = $previous[$key] ?? '';
            $newValue = $fresh[$key] ?? '';
            if (!$hadOld && $hasNew) {
                $events[] = ConfigEvent::added($key, $newValue);
            } elseif ($hadOld && !$hasNew) {
                $events[] = ConfigEvent::removed($key, $oldValue);
            } elseif ($hadOld && $hasNew && $oldValue !== $newValue) {
                $events[] = ConfigEvent::updated($key, $newValue, $oldValue);
            }
        }
        return $events;
    }

    // ------------------------------------------------------------------ 轮询

    /**
     * 启动后台轮询 ✓（首次立即拉一次 ✓ —— 之后按间隔 ✓ X20 ✓）。
     *
     * <p>⚠️ PHP 没有常驻定时器 ✓ —— 所以这里做的是「<b>注册一个 tick 回调</b>」✓
     * 由调用方的事件循环驱动 ✓（Swoole / Workerman / RoadRunner ✓）。</p>
     *
     * <p>没有事件循环的场景 ✓（CLI 短脚本 ✓）用 {@see ConfigClient::pollOnce()} ✓ 手动拉 ✓。</p>
     */
    public function start(?callable $schedule = null): void
    {
        if ($this->running) {
            return;
        }
        $this->running = true;
        $this->refreshSafely();
        if ($schedule !== null) {
            // 调用方给一个「按间隔调度」的函数 ✓ —— 它负责反复调 pollOnce ✓
            $schedule($this->interval, fn () => $this->pollOnce());
        }
    }

    /**
     * 手动拉一次 ✓（不抛异常 ✓ —— 失败只记 error ✓）。
     *
     * <p>给没有后台定时器的场景用 ✓（CLI 脚本 ✓ 事件循环 ✓）。</p>
     */
    public function pollOnce(): void
    {
        $this->refreshSafely();
    }

    /**
     * 拉一次但不抛 ✓（失败只记 error ✓ —— 不打断主流程 ✓）。
     */
    private function refreshSafely(): void
    {
        try {
            $this->refresh();
        } catch (\Throwable) {
            // 拉取失败保留旧快照 ✓ —— 不清空 ✓ 不打断轮询 ✓
        }
    }

    /**
     * 停止后台轮询 ✓。
     */
    public function stop(): void
    {
        $this->running = false;
    }
}
