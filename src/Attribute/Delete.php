<?php

declare(strict_types=1);

namespace Hboot\Attribute;

/** DELETE 路由。 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class Delete extends Route
{
    /**
     * @param string[] $tags
     * @param array<string, mixed> $extra
     */
    public function __construct(
        string $path,
        string $summary = '',
        array $tags = [],
        array $extra = [],
    ) {
        parent::__construct($path, ['DELETE'], $summary, $tags, $extra);
    }
}
