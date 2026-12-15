<?php

declare(strict_types=1);

namespace Hboot\Testing;

/**
 * 断言失败。
 *
 * <p>独立于 PHPUnit 的异常类，方便在没有 PHPUnit 的场景下使用。</p>
 */
final class AssertionFailed extends \RuntimeException
{
}
