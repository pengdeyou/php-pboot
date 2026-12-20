<?php

declare(strict_types=1);

namespace Pboot\Exception;

/**
 * 框架基础异常 ✓。
 *
 * <p>表示「用法不对 / 配置不对」这类**编程期**错误 ✓
 * —— 与 {@see HttpException}（业务响应 ✓）区分开 ✓。</p>
 */
class PbootException extends \RuntimeException
{
}
