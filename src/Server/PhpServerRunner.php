<?php

declare(strict_types=1);

namespace Hboot\Server;

use Hboot\Request;
use Hboot\Response;
use Hboot\ResponseEmitter;

/**
 * PHP 内置服务器运行器。
 *
 * <p>两种用法：</p>
 * <ol>
 *   <li><b>路由脚本模式</b>（推荐）：{@code php -S 127.0.0.1:8080 -t public public/index.php}。
 *       脚本里 {@see run()} 只处理当前这一个请求，随后进程退出，交给内置服务器循环。</li>
 *   <li><b>独立进程模式</b>：{@see spawn()} 拉起 {@code php -S} 子进程，
 *       路由脚本由调用方提供（闭包无法跨进程传递，所以这个模式不接受闭包）。</li>
 * </ol>
 */
final class PhpServerRunner implements RunnerInterface
{
    public function __construct(
        private readonly string $host = '127.0.0.1',
        private readonly int $port = 8080,
        private readonly string $docRoot = 'public',
    ) {
    }

    /**
     * 路由脚本模式：处理当前请求并写出响应。
     */
    public function run(callable $handler): void
    {
        $response = $handler(Request::fromGlobals());
        (new ResponseEmitter())->emit($response);
    }

    /**
     * 独立进程模式：拉起 {@code php -S} 子进程。
     *
     * @param string $routerScript 路由脚本路径（通常是 public/index.php）
     */
    public function spawn(string $routerScript): void
    {
        $command = sprintf(
            '%s -S %s:%d -t %s %s',
            escapeshellarg(PHP_BINARY),
            $this->host,
            $this->port,
            escapeshellarg($this->docRoot),
            escapeshellarg($routerScript)
        );

        passthru($command, $exitCode);
        exit($exitCode);
    }
}
