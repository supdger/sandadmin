<?php

declare(strict_types=1);

namespace plugin\sandoa\app\service;

final readonly class OaActor
{
    /** @param list<string> $permissions */
    public function __construct(
        public string $id,
        public string $name,
        public array $permissions,
        public bool $isSuper = false,
    ) {
    }

    /** @param array<string, mixed> $raw */
    public static function fromArray(array $raw): self
    {
        $permissions = $raw['permissions'] ?? [];
        if (!is_array($permissions)) {
            $permissions = [];
        }

        return new self(
            is_string($raw['id'] ?? null) ? (string) $raw['id'] : '0',
            is_string($raw['name'] ?? null) ? (string) $raw['name'] : 'system',
            array_values(array_filter(array_map('strval', $permissions))),
            ($raw['is_super'] ?? false) === true,
        );
    }

    public function can(string $permission): bool
    {
        return $this->isSuper || in_array('*', $this->permissions, true) || in_array($permission, $this->permissions, true);
    }
}
