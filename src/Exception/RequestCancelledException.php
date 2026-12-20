<?php

declare(strict_types=1);

namespace Pboot\Exception;

/**
 * 请求已取消异常（行为规范 W23 ✓）。
 *
 * <p>客户端断开后**下游调用应当跟着中止** ✓ —— 数据库查询 / HTTP 调用
 * 白跑一遍就是纯浪费 ✗（连接、锁、带宽都搭进去了 ✗）。</p>
 */
final class RequestCancelledException extends \RuntimeException
{
    public function __construct(string $message = '请求已取消（客户端断开 ✓）')
    {
        parent::__construct($message);
    }
}
