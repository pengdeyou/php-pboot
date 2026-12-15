<?php

declare(strict_types=1);

namespace Hboot\Server;

use Hboot\Request;
use Hboot\Response;

/**
 * 运行器。
 *
 * <p>把「同一个应用」跑在不同运行时上：PHP 内置服务器、Swoole、Workerman……
 * 应用本身与运行时无关，运行时只负责把请求交进来、把响应写回去。</p>
 */
interface RunnerInterface
{
    /**
     * 启动服务并处理请求，直到进程结束。
     *
     * @param callable(Request): Response $handler 请求处理函数
     */
    public function run(callable $handler): void;
}
