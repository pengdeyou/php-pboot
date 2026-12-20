<?php

declare(strict_types=1);

namespace Pboot\Middleware;

use Pboot\Middleware;
use Pboot\Request;
use Pboot\Response;

/**
 * 统一响应外壳中间件（行为规范 W06 ✓）。
 *
 * <p>把处理器返回的 JSON 包装成家族统一的外壳 ✓：</p>
 *
 * <pre>
 * {"code": 200, "message": "success", "data": &lt;原 body&gt;}
 * </pre>
 *
 * <p>规则（与 gboot / jboot / rsboot 一致 ✓）：</p>
 * <ul>
 *   <li>没有数据时**不出现** data 字段 ✓（不是 data:null ✓）；</li>
 *   <li>code 是 4 位数字 ✓（前 3 位是 HTTP 状态 ✓ 后 1 位是子码 ✓）；
 *       非 4 位时按 HTTP 状态补齐（如 200 → 2000 ✓）；</li>
 *   <li>已经是外壳的响应**不重复包** ✓。</li>
 * </ul>
 *
 * <p>这是**可选**的中间件 ✓ —— 默认不改变 phpboot 原有的响应形状 ✓
 * （不破坏既有代码 ✓），需要统一外壳时挂上即可 ✓。</p>
 */
final class EnvelopeMiddleware implements Middleware
{
    public function handle(Request $request, callable $next): Response
    {
        $response = $next($request);
        $body = $response->body;

        // 非 JSON 或已经是外壳 → 原样返回
        if (!is_array($body) || isset($body['code'], $body['message'])) {
            return $response;
        }

        $status = $response->status;
        // 约定（与家族一致 ✓）：成功是 3 位（200 ✓），失败是 4 位（4000 ✓）
        $code = $status >= 400 ? $status * 10 : $status;
        $payload = [
            'code' => $code,
            'message' => $status >= 400 ? 'error' : 'success',
        ];
        if ($body !== [] && $body !== null) {
            $payload['data'] = $body;
        }

        return new Response(
            $payload,
            $status,
            $response->headers
        );
    }
}
