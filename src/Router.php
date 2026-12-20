<?php

declare(strict_types=1);

namespace Pboot;

use Pboot\Exception\HttpException;

/**
 * 路由器。
 *
 * <p>负责登记路由并按「方法 + 路径」匹配请求，
 * 路径模板语法与 FastAPI 一致：{@code /items/{item_id}}。</p>
 */
final class Router
{
    /** @var array<int, Route> 已登记路由 */
    private array $routes = [];

    /** @var array<string, string> 模板 → 编译好的正则（进程级缓存） */
    private static array $patterns = [];

    /**
     * 登记路由。
     *
     * <p>同一方法 + 同一路径**重复注册直接抛异常**（行为规范 W04 ✓）——
     * 静默覆盖会让「以为改的是 A、其实改的是 B」✗ 这类事故很难查 ✓。</p>
     */
    public function add(Route $route): self
    {
        foreach ($this->routes as $existing) {
            if ($existing->path !== $route->path) {
                continue;
            }
            foreach ($route->methods as $method) {
                if (in_array($method, $existing->methods, true)) {
                    throw new \Pboot\Exception\PbootException(sprintf(
                        '路由冲突：%s %s',
                        strtoupper($method),
                        $route->path
                    ));
                }
            }
        }
        $this->routes[] = $route;
        return $this;
    }

    /** 已登记的路由。 */
    public function routes(): array
    {
        return $this->routes;
    }

    /**
     * 匹配路由。
     *
     * @return array{0: Route, 1: array<string, string>}|null 命中时返回路由与路径参数
     * @throws HttpException 路径存在但方法不匹配（405）
     */
    public function match(string $method, string $path): ?array
    {
        $method = strtoupper($method);
        $pathMatched = false;

        // **静态路由优先于参数路由**（行为规范 W01 ✓）
        // 两轮扫描：先只找没有占位符的 ✓ 再找带占位符的 ✓
        // —— 否则 /users/me 会被先注册的 /users/{id} 抢走 ✗
        for ($pass = 0; $pass < 2; $pass++) {
            $wantStatic = $pass === 0;
            foreach ($this->routes as $route) {
                $isStatic = !str_contains($route->path, '{');
                if ($isStatic !== $wantStatic) {
                    continue;
                }
                $params = self::matchPath($route->path, $path);
                if ($params === null) {
                    continue;
                }
                $pathMatched = true;
                if (in_array($method, $route->methods, true)) {
                    return [$route, $params];
                }
            }
        }

        if ($pathMatched) {
            throw new HttpException(405, 'Method Not Allowed');
        }
        return null;
    }

    /**
     * 编译路径模板成正则。
     *
     * <p>先按占位符切分，再逐段转义：直接 preg_quote 整条模板会把 {id} 变成 \{id\}，
     * 占位符就认不出了。</p>
     *
     * <p>支持两种占位符（行为规范 W02 ✓）：</p>
     * <ul>
     *   <li>{@code {name}} —— 取**一段** ✓；</li>
     *   <li>{@code {name:path}} —— 取**剩余全部段** ✓（只能放在末尾 ✓）。</li>
     * </ul>
     */
    private static function compilePattern(string $template): string
    {
        $parts = preg_split(
            '/(\{[A-Za-z_][A-Za-z0-9_]*(?::[A-Za-z_][A-Za-z0-9_]*)?\})/',
            $template,
            -1,
            PREG_SPLIT_DELIM_CAPTURE
        ) ?: [];

        $pattern = '';
        foreach ($parts as $part) {
            if (preg_match(
                '/^\{([A-Za-z_][A-Za-z0-9_]*)(?::([A-Za-z_][A-Za-z0-9_]*))?\}$/',
                $part,
                $matches
            ) === 1) {
                $name = $matches[1];
                $converter = $matches[2] ?? '';
                // path 转换器：吃掉剩余全部段 ✓（贪婪匹配 ✓）
                $pattern .= $converter === 'path'
                    ? '(?P<' . $name . '>.+)'
                    : '(?P<' . $name . '>[^/]+)';
                continue;
            }
            $pattern .= preg_quote($part, '#');
        }
        return $pattern;
    }

    /**
     * 路径模板匹配；命中返回路径参数。
     *
     * @return array<string, string>|null
     */
    public static function matchPath(string $template, string $path): ?array
    {
        $pattern = self::$patterns[$template] ??= self::compilePattern($template);

        if (preg_match('#^' . $pattern . '$#', $path, $matches) !== 1) {
            return null;
        }

        $params = [];
        foreach ($matches as $key => $value) {
            if (!is_int($key)) {
                $params[$key] = $value;
            }
        }
        return $params;
    }
}
