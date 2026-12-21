<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Contract;

/**
 * 冻结的 CRUD 候选变更计划 DTO。
 */
final readonly class CandidatePlan
{
    /**
     * @param array<string, ?string> $readSet   相对路径 => 基线 SHA256（不存在为 null）
     * @param list<string>           $writeSet  允许写入/删除的逐文件白名单
     * @param list<PlannedFile>      $files
     */
    public function __construct(
        public string $planId,
        public string $module,
        public string $resource,
        public string $baseHead,
        public array $readSet,
        public array $writeSet,
        public array $files,
        public bool $runContractBuild = false,
    ) {
    }

    /**
     * 判断指定路径是否在计划中明确授权删除。
     */
    public function isDeleteAllowed(string $path): bool
    {
        foreach ($this->files as $file) {
            if ($file->path === $path && $file->action === PlannedFile::ACTION_DELETE) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'plan_id' => $this->planId,
            'module' => $this->module,
            'resource' => $this->resource,
            'base_head' => $this->baseHead,
            'read_set' => $this->readSet,
            'write_set' => $this->writeSet,
            'files' => array_map(static fn (PlannedFile $file): array => $file->toArray(), $this->files),
            'run_contract_build' => $this->runContractBuild,
        ];
    }
}
