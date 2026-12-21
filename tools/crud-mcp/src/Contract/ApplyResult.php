<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Contract;

/**
 * 事务应用结果 DTO。
 */
final readonly class ApplyResult
{
    /**
     * @param list<string> $appliedFiles
     */
    public function __construct(
        public string $runId,
        public string $planId,
        public string $status,
        public bool $idempotent,
        public array $appliedFiles,
        public string $manifestPath,
        public string $message,
    ) {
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
            'idempotent' => $this->idempotent,
            'applied_files' => $this->appliedFiles,
            'manifest_path' => $this->manifestPath,
            'message' => $this->message,
        ];
    }
}
