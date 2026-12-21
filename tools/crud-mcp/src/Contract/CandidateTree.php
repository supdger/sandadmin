<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Contract;

/**
 * 隔离候选树 DTO。
 */
final readonly class CandidateTree
{
    /**
     * @param list<CandidateFile>  $files
     * @param array<string, mixed> $contractReport
     */
    public function __construct(
        public string $planId,
        public string $rootDir,
        public array $files,
        public array $contractReport = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'plan_id' => $this->planId,
            'root_dir' => $this->rootDir,
            'files' => array_map(static fn (CandidateFile $file): array => $file->toArray(), $this->files),
            'contract_report' => $this->contractReport,
        ];
    }
}
