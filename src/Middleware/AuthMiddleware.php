<?php

declare(strict_types=1);

namespace Hboot\Middleware;

use Hboot\Auth\Jwt;
use Hboot\Exception\HttpException;
use Hboot\Middleware;
use Hboot\Request;
use Hboot\Response;

/**
 * 鉴权中间件。
 *
 * <p>校验 Bearer 令牌（HS256），把声明写进请求上下文供控制器使用。</p>
 *
 * <pre>{@code
 * $app->use(new AuthMiddleware(secret: $config['jwt_secret']));
 *
 * #[Get('/me')]
 * public function me(Request $request): array {
 *     return $request->context()->get('auth');   // 令牌声明
 * }
 * }</pre>
 */
final class AuthMiddleware implements Middleware
{
    public function __construct(
        private readonly string $secret,
        private readonly string $header = 'Authorization',
        private readonly string $scheme = 'Bearer',
        private readonly string $contextKey = 'auth',
        private readonly bool $required = true,
    ) {
    }

    public function handle(Request $request, callable $next): Response
    {
        $token = $this->extractToken($request);

        if ($token === null) {
            if (!$this->required) {
                return $next($request);
            }
            throw new HttpException(401, '未提供认证凭据');
        }

        $claims = Jwt::decode($token, $this->secret);
        $request->context()->set($this->contextKey, $claims);

        return $next($request);
    }

    /**
     * 从请求头取出令牌。
     */
    private function extractToken(Request $request): ?string
    {
        $header = $request->header($this->header);
        if ($header === null || $header === '') {
            return null;
        }

        if ($this->scheme !== '') {
            $prefix = $this->scheme . ' ';
            if (stripos($header, $prefix) !== 0) {
                return null;
            }
            $header = substr($header, strlen($prefix));
        }

        $header = trim($header);
        return $header === '' ? null : $header;
    }
}
