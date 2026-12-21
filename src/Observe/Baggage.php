<?php

declare(strict_types=1);

namespace Pboot\Observe;

/**
 * 跨服务携带的业务上下文 ✓ —— 行为规范 T19 ✓。
 *
 * <p>格式：{@code key1=value1,key2=value2} ✓。</p>
 *
 * <p><b>只放安全信息</b> ✓ —— baggage 会出现在**每一个**下游请求里 ✓。</p>
 */
final class Baggage
{
    /** @var array<string, string> */
    private array $values = [];

    private function __construct()
    {
    }

    /** 新建一份 baggage ✓（T19 ✓）。 */
    public static function create(): self
    {
        return new self();
    }

    /**
     * 设置一项 ✓（T19 ✓）—— 空键忽略 ✓（T20 ✓ 同口径 ✓）。
     */
    public function set(string $key, string $value): self
    {
        if ($key === '') {
            return $this;
        }
        $this->values[$key] = $value;
        return $this;
    }

    /** 取一项 ✓（T19 ✓）。 */
    public function get(string $key): string
    {
        return $this->values[$key] ?? '';
    }

    /** 复制一份 ✓（T19 ✓ 透传时不能改到原对象 ✓）。 */
    public function copy(): self
    {
        $out = new self();
        $out->values = $this->values;
        return $out;
    }

    /**
     * 拼成头 ✓（T19 ✓）—— 按 key 排序 ✓ 输出要确定性 ✓。
     */
    public function format(): string
    {
        if ($this->values === []) {
            return '';
        }
        $keys = array_keys($this->values);
        sort($keys);
        $parts = [];
        foreach ($keys as $key) {
            $parts[] = $key . '=' . $this->values[$key];
        }
        return implode(',', $parts);
    }

    /**
     * 解析 baggage 头 ✓（T19 ✓）。
     */
    public static function parse(?string $header): self
    {
        $out = new self();
        if ($header === null || $header === '') {
            return $out;
        }
        foreach (explode(',', $header) as $pair) {
            $pair = trim($pair);
            if ($pair === '') {
                continue;
            }
            $index = strpos($pair, '=');
            if ($index === false || $index <= 0) {
                continue;
            }
            $key = trim(substr($pair, 0, $index));
            if ($key === '') {
                continue;
            }
            $out->values[$key] = trim(substr($pair, $index + 1));
        }
        return $out;
    }
}
