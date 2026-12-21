<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tx;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Sandadmin\CrudMcp\Contract\CandidateFile;
use Sandadmin\CrudMcp\Contract\CandidatePlan;
use Sandadmin\CrudMcp\Contract\CandidateTree;
use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\ErrorCode;
use Sandadmin\CrudMcp\Contract\PlannedFile;
use Sandadmin\CrudMcp\Security\PathGuard;
use SplFileInfo;

/**
 * 隔离候选树构建、受控 contract-build 执行与全量差异安全审计器。
 */
final readonly class CandidateWorkspace
{
    public function __construct(
        private PathGuard $pathGuard,
        private AtomicWriter $writer = new AtomicWriter(),
    ) {
    }

    /**
     * 在隔离目录中验证候选树（含可选 contract-build 产物）并输出审核通过的变更列表。
     *
     * @return list<CandidateFile>
     */
    public function auditChanges(
        CandidatePlan $plan,
        CandidateTree $tree,
        ?ContractRunnerInterface $contractRunner = null,
    ): array {
        if ($tree->planId !== $plan->planId) {
            throw new CrudMcpException(
                ErrorCode::INVALID_ARGUMENT,
                '候选树 plan_id 与变更计划不匹配',
                ['plan_id' => $plan->planId, 'tree_plan_id' => $tree->planId],
            );
        }

        /** @var array<string, CandidateFile> $changes */
        $changes = [];

        foreach ($tree->files as $file) {
            $normalized = $this->pathGuard->normalize($file->path);
            $changes[$normalized] = new CandidateFile(
                path: $normalized,
                action: $file->action,
                content: $file->content,
                sha256: $file->sha256,
                bytes: $file->bytes,
            );
        }

        if ($plan->runContractBuild) {
            if ($contractRunner === null) {
                throw new CrudMcpException(
                    ErrorCode::TX_CONTRACT_FAILED,
                    '计划要求运行 contract-build 但未配置执行器',
                    ['plan_id' => $plan->planId],
                );
            }
            $changes = $this->mergeContractChanges($plan, $tree, $changes, $contractRunner);
        }

        $paths = array_keys($changes);
        $this->pathGuard->assertNoCaseCollisions($paths);

        $writeSet = [];
        foreach ($plan->writeSet as $allowed) {
            $writeSet[] = $this->pathGuard->normalize($allowed);
        }

        ksort($changes);
        $audited = [];
        foreach ($changes as $relative => $file) {
            $this->auditSingleFile($plan, $file, $writeSet);
            $audited[] = $file;
        }

        return $audited;
    }

    /**
     * @param list<string> $writeSet
     */
    private function auditSingleFile(CandidatePlan $plan, CandidateFile $file, array $writeSet): void
    {
        $relative = $file->path;
        $policy = $this->pathGuard->policy();

        if ($policy->isPublishedMigration($relative)) {
            throw new CrudMcpException(
                ErrorCode::TX_MIGRATION_IMMUTABLE,
                '候选变更试图修改或删除已发布迁移文件',
                ['path' => $relative, 'action' => $file->action],
            );
        }

        if ($policy->isForbiddenPlugin($relative)) {
            throw new CrudMcpException(
                ErrorCode::TX_PLUGIN_CHANGE_DENIED,
                '候选变更试图修改非宿主插件目录文件',
                ['path' => $relative, 'action' => $file->action],
            );
        }

        if ($policy->isForbiddenPath($relative)) {
            throw new CrudMcpException(
                ErrorCode::SECURITY_PATH_DENIED,
                '候选变更命中安全禁止路径',
                ['path' => $relative, 'action' => $file->action],
            );
        }

        if ($file->action === PlannedFile::ACTION_DELETE && !$plan->isDeleteAllowed($relative)) {
            throw new CrudMcpException(
                ErrorCode::TX_UNAUTHORIZED_DELETE,
                '检测到未在变更计划中授权的文件删除',
                ['path' => $relative],
            );
        }

        if (!in_array($relative, $writeSet, true)) {
            throw new CrudMcpException(
                ErrorCode::TX_UNEXPECTED_WRITE,
                '检测到不在 write_set 白名单内的未知写入或变更',
                ['path' => $relative, 'action' => $file->action],
            );
        }

        if ($file->action !== PlannedFile::ACTION_DELETE && $file->content === null) {
            throw new CrudMcpException(
                ErrorCode::INVALID_ARGUMENT,
                '非删除变更缺少文件内容',
                ['path' => $relative, 'action' => $file->action],
            );
        }

        // 核验目标仓库侧路径安全（symlink 逃逸、hardlink、磁盘大小写碰撞）
        $this->pathGuard->resolveForWrite($relative, $writeSet);
    }

    /**
     * 在隔离临时目录中执行 contract-build 并捕获其全量文件差异。
     *
     * @param array<string, CandidateFile> $initialChanges
     *
     * @return array<string, CandidateFile>
     */
    private function mergeContractChanges(
        CandidatePlan $plan,
        CandidateTree $tree,
        array $initialChanges,
        ContractRunnerInterface $contractRunner,
    ): array {
        $isolatedDir = sys_get_temp_dir() . '/crud-mcp-iso-' . bin2hex(random_bytes(8));
        if (!@mkdir($isolatedDir, 0755, true) && !is_dir($isolatedDir)) {
            throw new CrudMcpException(
                ErrorCode::TX_CONTRACT_FAILED,
                '无法创建隔离候选目录',
                ['dir' => $isolatedDir],
            );
        }

        try {
            // 1. 若调用方提供了候选根目录，复制其中文件到隔离区
            if ($tree->rootDir !== '' && is_dir($tree->rootDir)) {
                $this->copyDirectory($tree->rootDir, $isolatedDir);
            }

            // 2. 同步仓库中 readSet / writeSet 已有基线文件（不覆盖候选树已放置的变更）
            $baselinePaths = array_values(array_unique(array_merge(array_keys($plan->readSet), $plan->writeSet)));
            foreach ($baselinePaths as $rawPath) {
                $normalized = $this->pathGuard->normalize($rawPath);
                $targetInIso = $isolatedDir . '/' . $normalized;
                if (is_file($targetInIso)) {
                    continue;
                }
                $repoFile = $this->pathGuard->resolveForRead($normalized);
                if (is_file($repoFile)) {
                    $rawContent = @file_get_contents($repoFile);
                    if (is_string($rawContent)) {
                        $this->writer->write($targetInIso, $rawContent);
                    }
                }
            }

            // 3. 将显式 CandidateFile 写入隔离区
            foreach ($initialChanges as $relative => $file) {
                $targetInIso = $isolatedDir . '/' . $relative;
                if ($file->action === PlannedFile::ACTION_DELETE) {
                    if (is_file($targetInIso)) {
                        @unlink($targetInIso);
                    }
                } elseif ($file->content !== null) {
                    $this->writer->write($targetInIso, $file->content);
                }
            }

            // 4. 记录 contract-build 前的隔离目录全量文件快照
            $beforeScan = $this->scanDirectory($isolatedDir);

            // 5. 受控执行 contract-build
            $contractRunner->run($isolatedDir, $this->pathGuard->policy()->repoRoot);

            // 6. 扫描 contract-build 后的隔离目录全量文件快照并提取差异
            $afterScan = $this->scanDirectory($isolatedDir);
            $merged = $initialChanges;

            foreach ($afterScan as $relative => $afterHash) {
                if (!array_key_exists($relative, $beforeScan) || $beforeScan[$relative] !== $afterHash) {
                    $absFile = $isolatedDir . '/' . $relative;
                    $content = @file_get_contents($absFile);
                    if (!is_string($content)) {
                        throw new CrudMcpException(
                            ErrorCode::TX_CONTRACT_FAILED,
                            '无法读取 contract-build 产物文件',
                            ['path' => $relative],
                        );
                    }
                    $repoAbs = $this->pathGuard->policy()->repoRoot . '/' . $relative;
                    $action = is_file($repoAbs) ? PlannedFile::ACTION_UPDATE : PlannedFile::ACTION_CREATE;
                    $merged[$relative] = new CandidateFile(
                        path: $relative,
                        action: $action,
                        content: $content,
                        sha256: $afterHash,
                        bytes: strlen($content),
                    );
                }
            }

            foreach ($beforeScan as $relative => $beforeHash) {
                if (!array_key_exists($relative, $afterScan)) {
                    $merged[$relative] = new CandidateFile(
                        path: $relative,
                        action: PlannedFile::ACTION_DELETE,
                        content: null,
                        sha256: null,
                        bytes: 0,
                    );
                }
            }

            return $merged;
        } finally {
            $this->removeDirectory($isolatedDir);
        }
    }

    /**
     * 递归扫描目录返回 相对路径 => sha256 映射。
     *
     * @return array<string, string>
     */
    private function scanDirectory(string $rootDir): array
    {
        $rootClean = rtrim(str_replace('\\', '/', $rootDir), '/');
        $result = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($rootDir, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                continue;
            }
            $full = str_replace('\\', '/', $item->getPathname());
            if (!str_starts_with($full, $rootClean . '/')) {
                continue;
            }
            $relative = substr($full, strlen($rootClean) + 1);
            if ($relative === '.crud-mcp-contract-report.json') {
                continue;
            }
            $hash = hash_file('sha256', $item->getPathname());
            if ($hash !== false) {
                $result[$relative] = $hash;
            }
        }

        ksort($result);
        return $result;
    }

    private function copyDirectory(string $sourceDir, string $targetDir): void
    {
        $sourceClean = rtrim(str_replace('\\', '/', $sourceDir), '/');
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceDir, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                continue;
            }
            $full = str_replace('\\', '/', $item->getPathname());
            if (!str_starts_with($full, $sourceClean . '/')) {
                continue;
            }
            $relative = substr($full, strlen($sourceClean) + 1);
            $content = @file_get_contents($item->getPathname());
            if (is_string($content)) {
                $this->writer->write($targetDir . '/' . $relative, $content);
            }
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
