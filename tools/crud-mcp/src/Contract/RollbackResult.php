<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Contract;

/**
 * 安全回滚结果 DTO。
 */
final readonly class RollbackResult
{
    public const string STATUS_ROLLED_BACK = 'rolled_back';
    public const string STATUS_ALREADY_DONE = 'already_rolled_back';
    public const string STATUS_REJECTED = 'rejected';

    /**
     * @param list<string> $restoredFiles
     * @param list<string> $removedFiles
     * @param list<string> $conflicts
     */
    public function __construct(
        public string $runId,
        public string $status,
        public array $restoredFiles,
        public array $removedFiles,
        public ?ErrorCode $errorCode,
        public array $conflicts,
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
            'status' => $this->status,
            'restored_files' => $this->restoredFiles,
            'removed_files' => $this->removedFiles,
            'error_code' => $this->errorCode?->value,
            'conflicts' => $this->conflicts,
            'message' => $this->message,
        ];
    }
}
