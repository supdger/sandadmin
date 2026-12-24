<?php

declare(strict_types=1);

namespace plugin\sanddependentprobe\app;

#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_CLASS)]
final class Permission
{
    public function __construct(
        public ?string $title = null,
        public ?string $slug = null,
    ) {
    }
}
