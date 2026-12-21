<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Contract;

/**
 * 持久化运行清单 DTO（记录事务全生命周期状态与文件 SHA256 快照）。
 */
final readonly class RunManifest
{
    public const string STATUS_PENDING = 'pending';
    public const string STATUS_APPLYING = 'applying';
    public const string STATUS_APPLIED = 'applied';
    public const string STATUS_ROLLED_BACK = 'rolled_back';
    public const string STATUS_FAILED = 'failed';
    public const string STATUS_RECOVERY_REQUIRED = 'recovery_required';

    /**
     * @param list<ManifestFile> $files
     * @param list<string>       $notes
     */
    public function __construct(
        public string $runId,
        public string $planId,
        public string $status,
        public string $baseHead,
        public ?string $committedHead,
        public string $createTime,
        public string $updateTime,
        public array $files,
        public array $notes = [],
    ) {
    }

    /**
     * @param list<ManifestFile>|null $files
     * @param list<string>|null       $notes
     */
    public function withStatus(
        string $status,
        string $updateTime,
        ?array $files = null,
        ?array $notes = null,
        ?string $committedHead = null,
    ): self {
        return new self(
            runId: $this->runId,
            planId: $this->planId,
            status: $status,
            baseHead: $this->baseHead,
            committedHead: $committedHead ?? $this->committedHead,
            createTime: $this->createTime,
            updateTime: $updateTime,
            files: $files ?? $this->files,
            notes: $notes ?? $this->notes,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'run_id' => $this->runId,
            'plan_id' => $this->planId,
            'status' => $this->status,
            'base_head' => $this->baseHead,
            'committed_head' => $this->committedHead,
            'create_time' => $this->createTime,
            'update_time' => $this->updateTime,
            'files' => array_map(static fn (ManifestFile $file): array => $file->toArray(), $this->files),
            'notes' => $this->notes,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        $rawFiles = is_array($payload['files'] ?? null) ? $payload['files'] : [];
        $files = [];
        foreach ($rawFiles as $entry) {
            if (is_array($entry)) {
                /** @var array<string, mixed> $entry */
                $files[] = ManifestFile::fromArray($entry);
            }
        }

        $rawNotes = is_array($payload['notes'] ?? null) ? $payload['notes'] : [];
        $notes = [];
        foreach ($rawNotes as $note) {
            if (is_string($note)) {
                $notes[] = $note;
            }
        }

        return new self(
            runId: is_string($payload['run_id'] ?? null) ? $payload['run_id'] : '',
            planId: is_string($payload['plan_id'] ?? null) ? $payload['plan_id'] : '',
            status: is_string($payload['status'] ?? null) ? $payload['status'] : self::STATUS_PENDING,
            baseHead: is_string($payload['base_head'] ?? null) ? $payload['base_head'] : '',
            committedHead: is_string($payload['committed_head'] ?? null) ? $payload['committed_head'] : null,
            createTime: is_string($payload['create_time'] ?? null) ? $payload['create_time'] : '',
            updateTime: is_string($payload['update_time'] ?? null) ? $payload['update_time'] : '',
            files: $files,
            notes: $notes,
        );
    }
}
