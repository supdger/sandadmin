<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Workspace;

/**
 * Git 工作区与文件摘要基线快照。
 */
final readonly class WorkspaceSnapshot
{
    /**
     * @param list<string>           $dirtyFiles
     * @param array<string, ?string> $fileDigests
     */
    public function __construct(
        public string $repoRoot,
        public string $branch,
        public string $headCommit,
        public array $dirtyFiles,
        public array $fileDigests,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'repo_root' => $this->repoRoot,
            'branch' => $this->branch,
            'head_commit' => $this->headCommit,
            'dirty_files' => $this->dirtyFiles,
            'file_digests' => $this->fileDigests,
        ];
    }
}
