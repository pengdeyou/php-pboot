<?php

declare(strict_types=1);

namespace Pboot\View;

/** 标记为「已安全、不再转义」的字符串（对齐 V04 safe 过滤器）。 */
final class SafeString
{
    public function __construct(public readonly string $value)
    {
    }
}
