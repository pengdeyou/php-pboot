<?php

declare(strict_types=1);

namespace Pboot\Middleware;

use Pboot\Middleware;
use Pboot\Request;
use Pboot\Response;

/**
 * 静态文件中间件（行为规范 W20 ✓）。
 *
 * <p>规则 ✓（与家族其它实现一致 ✓）：</p>
 * <ul>
 *   <li>ETag 命中（{@code If-None-Match}）→ **304** ✓；</li>
 *   <li>Range 请求 → **206 + Content-Range** ✓；</li>
 *   <li>路径穿越（{@code ../}）→ **拒绝** ✓（解析后必须落在根目录内 ✓）；</li>
 *   <li>文件不存在 → 交给下一个（最后是 404 ✓）。</li>
 * </ul>
 *
 * <pre>{@code
 * $app->use(new StaticFileMiddleware(public_path(), '/static'));
 * }</pre>
 */
final class StaticFileMiddleware implements Middleware
{
    /**
     * @param string $root 静态根目录 ✓
     * @param string $prefix 挂载前缀（默认 "/static" ✓ 空串 = 挂根 ✓）
     */
    public function __construct(
        private readonly string $root,
        private readonly string $prefix = '/static',
    ) {
    }

    /**
     * 处理请求。
     *
     * @param callable(Request): Response $next 下一个中间件或路由处理器 ✓
     */
    public function handle(Request $request, callable $next): Response
    {
        if (!in_array($request->method, ['GET', 'HEAD'], true)) {
            return $next($request);
        }
        if ($this->prefix !== '' && !str_starts_with($request->path, $this->prefix)) {
            return $next($request);
        }

        $relative = $this->prefix === '' ? $request->path : substr($request->path, strlen($this->prefix));
        $relative = ltrim(rawurldecode($relative), '/');
        if ($relative === '') {
            return $next($request);
        }

        $root = realpath($this->root);
        if ($root === false) {
            return $next($request);
        }

        // 路径穿越 → 拒绝 ✓（解析后必须落在根目录内 ✓）
        // 先按「不跟随符号链接」的方式规范化 ✓ —— 逃出根目录立刻 403 ✓
        $normalized = self::normalizePath($root . DIRECTORY_SEPARATOR . $relative);
        if (!str_starts_with($normalized, $root . DIRECTORY_SEPARATOR)) {
            return Response::json(['code' => 4030, 'message' => '禁止访问'], 403);
        }
        if (!is_file($normalized)) {
            // 文件不存在 → 交给下一个（最后是 404 ✓）
            return $next($request);
        }
        // 再按 realpath 兜一层（符号链接指向根目录外 ✓ 同样拒绝 ✓）
        $target = realpath($normalized);
        if ($target === false || !str_starts_with($target, $root . DIRECTORY_SEPARATOR)) {
            return Response::json(['code' => 4030, 'message' => '禁止访问'], 403);
        }

        $size = (int) filesize($target);
        $etag = '"' . md5((string) filemtime($target) . '-' . $size) . '"';
        $headers = [
            'Content-Type' => mime_content_type($target) ?: 'application/octet-stream',
            'ETag' => $etag,
            'Accept-Ranges' => 'bytes',
        ];

        // ETag 命中 → 304 ✓
        $ifNoneMatch = $request->header('If-None-Match');
        if ($ifNoneMatch !== null && $ifNoneMatch === $etag) {
            return new Response(null, 304, $headers);
        }

        // Range → 206 + Content-Range ✓
        $range = $request->header('Range');
        if ($range !== null && preg_match('/^bytes=(\d*)-(\d*)$/', $range, $matches) === 1) {
            $start = $matches[1] === '' ? max(0, $size - (int) $matches[2]) : (int) $matches[1];
            $end = ($matches[2] === '' || $matches[1] === '') ? $size - 1 : min($size - 1, (int) $matches[2]);
            if ($start > $end || $start >= $size) {
                return new Response(null, 416, $headers + ['Content-Range' => 'bytes */' . $size]);
            }
            $length = $end - $start + 1;
            $content = (string) file_get_contents($target, false, null, $start, $length);
            $headers['Content-Range'] = sprintf('bytes %d-%d/%d', $start, $end, $size);
            $headers['Content-Length'] = (string) $length;
            return Response::raw($content, 206, $headers);
        }

        $content = (string) file_get_contents($target);
        $headers['Content-Length'] = (string) strlen($content);
        return Response::raw($content, 200, $headers);
    }

    /**
     * 规范化路径（解析 {@code .} 与 {@code ..} ✓ **不跟随符号链接** ✓）。
     *
     * @param string $path 原始路径 ✓
     * @return string 规范化后的绝对路径 ✓
     */
    private static function normalizePath(string $path): string
    {
        $parts = explode('/', str_replace('\\', '/', $path));
        $stack = [];
        foreach ($parts as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($stack);
                continue;
            }
            $stack[] = $part;
        }
        return '/' . implode('/', $stack);
    }
}
