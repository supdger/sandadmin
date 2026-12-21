<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Contract;

/**
 * 运行清单中的单文件变更与前后快照记录。
 */
final readonly class ManifestFile
{
    public function __construct(
        public string $path,
        public string $action,
        public bool $beforeExists,
        public ?string $beforeSha256,
        public ?string $beforeSnapshot,
        public ?string $afterSha256,
        public ?string $afterSnapshot,
        public bool $applied,
    ) {
    }

    public function withApplied(bool $applied): self
    {
        return new self(
            path: $this->path,
            action: $this->action,
            beforeExists: $this->beforeExists,
            beforeSha256: $this->beforeSha256,
            beforeSnapshot: $this->beforeSnapshot,
            afterSha256: $this->afterSha256,
            afterSnapshot: $this->afterSnapshot,
            applied: $applied,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'path' => $this->path,
            'action' => $this->action,
            'before_exists' => $this->beforeExists,
            'before_sha256' => $this->beforeSha256,
            'before_snapshot' => $this->beforeSnapshot,
            'after_sha256' => $this->afterSha256,
            'after_snapshot' => $this->afterSnapshot,
            'applied' => $this->applied,
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromArray(array $row): self
    {
        return new self(
            path: is_string($row['path'] ?? null) ? $row['path'] : '',
            action: is_string($row['action'] ?? null) ? $row['action'] : '',
            beforeExists: (bool) ($row['before_exists'] ?? false),
            beforeSha256: is_string($row['before_sha256'] ?? null) ? $row['before_sha256'] : null,
            beforeSnapshot: is_string($row['before_snapshot'] ?? null) ? $row['before_snapshot'] : null,
            afterSha256: is_string($row['after_sha256'] ?? null) ? $row['after_sha256'] : null,
            afterSnapshot: is_string($row['after_snapshot'] ?? null) ? $row['after_snapshot'] : null,
            applied: (bool) ($row['applied'] ?? false),
        );
    }
}
