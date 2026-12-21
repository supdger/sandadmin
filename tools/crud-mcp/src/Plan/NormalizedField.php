<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Plan;

/**
 * 归一化后的单个字段规格。
 */
final readonly class NormalizedField
{
    public function __construct(
        public string $name,
        public string $type,
        public bool $nullable,
        public bool $unique,
        public string $comment,
        public mixed $default,
        public bool $hasDefault,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'type' => $this->type,
            'nullable' => $this->nullable,
            'unique' => $this->unique,
            'comment' => $this->comment,
            'default' => $this->default,
            'has_default' => $this->hasDefault,
        ];
    }
}
