<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tx;

use Sandadmin\CrudMcp\Contract\ApplyResult;
use Sandadmin\CrudMcp\Contract\CandidateFile;
use Sandadmin\CrudMcp\Contract\CandidatePlan;
use Sandadmin\CrudMcp\Contract\CandidateTree;
use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\ErrorCode;
use Sandadmin\CrudMcp\Contract\ManifestFile;
use Sandadmin\CrudMcp\Contract\PlannedFile;
use Sandadmin\CrudMcp\Contract\RollbackResult;
use Sandadmin\CrudMcp\Contract\RunManifest;
use Sandadmin\CrudMcp\Contract\TransactionInterface;
use Sandadmin\CrudMcp\Security\PathGuard;
use Sandadmin\CrudMcp\Workspace\WorkspaceBaseline;
use Sandadmin\CrudMcp\Workspace\WriteLock;
use Throwable;

/**
 * 原子事务应用、部分失败补偿、崩溃恢复与安全回滚引擎。
 * 严禁调用 git checkout/reset/discard_edits；所有回滚严格基于 run_manifest 与 SHA256 核验。
 */
final readonly class TransactionEngine implements TransactionInterface
{
    public function __construct(
        private PathGuard $pathGuard,
        private WorkspaceBaseline $baseline,
        private WriteLock $writeLock,
        private ManifestStore $manifestStore,
        private CandidateWorkspace $workspace,
        private AtomicWriter $writer = new AtomicWriter(),
        private ?ContractRunnerInterface $contractRunner = null,
        private FailureHookInterface $failureHook = new NullFailureHook(),
    ) {
    }

    public function loadManifest(string $runId): ?RunManifest
    {
        return $this->manifestStore->load($runId);
    }

    public function apply(CandidatePlan $plan, CandidateTree $tree): ApplyResult
    {
        $ownerId = 'apply:' . $plan->planId;
        $this->writeLock->acquire($ownerId);

        try {
            // 1. 幂等检查：相同 plan_id 已应用且磁盘文件 SHA256 与清单完全一致时零写入返回
            $existing = $this->manifestStore->findAppliedByPlan($plan->planId);
            if ($existing !== null && $this->matchesAfterState($existing)) {
                $appliedPaths = array_map(
                    static fn (ManifestFile $file): string => $file->path,
                    $existing->files,
                );
                return new ApplyResult(
                    runId: $existing->runId,
                    planId: $existing->planId,
                    status: RunManifest::STATUS_APPLIED,
                    idempotent: true,
                    appliedFiles: $appliedPaths,
                    manifestPath: $this->manifestStore->manifestPath($existing->runId),
                    message: '相同计划已处于应用完成状态，幂等跳过写入',
                );
            }

            // 2. 核验 read_set 基线摘要未发生漂移
            $this->baseline->verifyDigests($plan->readSet);

            // 3. 在隔离候选树中执行全量安全审核（含可选 contract-build 差异捕捉）
            $changes = $this->workspace->auditChanges($plan, $tree, $this->contractRunner);

            // 4. 采集当前基线 HEAD 并准备 run_id 与前后快照
            $snapshot = $this->baseline->capture();
            $runId = $this->generateRunId();
            $now = gmdate('Y-m-d\TH:i:s\Z');

            $manifestFiles = $this->buildManifestFiles($runId, $changes, $plan->writeSet);
            $manifest = new RunManifest(
                runId: $runId,
                planId: $plan->planId,
                status: RunManifest::STATUS_APPLYING,
                baseHead: $snapshot->headCommit,
                committedHead: null,
                createTime: $now,
                updateTime: $now,
                files: $manifestFiles,
            );
            $manifestPath = $this->manifestStore->save($manifest);

            // 5. 逐文件原子写入并实时持久化进度；中途异常立即触发安全补偿
            $manifest = $this->executeWrites($manifest, $changes, $plan->writeSet);

            $doneTime = gmdate('Y-m-d\TH:i:s\Z');
            $doneManifest = $manifest->withStatus(RunManifest::STATUS_APPLIED, $doneTime);
            $this->manifestStore->save($doneManifest);

            $appliedPaths = array_map(
                static fn (ManifestFile $file): string => $file->path,
                $doneManifest->files,
            );

            return new ApplyResult(
                runId: $runId,
                planId: $plan->planId,
                status: RunManifest::STATUS_APPLIED,
                idempotent: false,
                appliedFiles: $appliedPaths,
                manifestPath: $manifestPath,
                message: '全部候选变更已原子应用并完成清单持久化',
            );
        } finally {
            $this->writeLock->release();
        }
    }

    public function recover(string $runId): RunManifest
    {
        $this->writeLock->acquire('recover:' . $runId);

        try {
            $manifest = $this->manifestStore->load($runId);
            if ($manifest === null) {
                throw new CrudMcpException(
                    ErrorCode::ROLLBACK_MANIFEST_MISSING,
                    '未找到指定的运行清单',
                    ['run_id' => $runId],
                );
            }

            if (
                $manifest->status !== RunManifest::STATUS_APPLYING
                && $manifest->status !== RunManifest::STATUS_RECOVERY_REQUIRED
            ) {
                return $manifest;
            }

            $conflicts = $this->findRecoveryConflicts($manifest);
            $now = gmdate('Y-m-d\TH:i:s\Z');

            if ($conflicts !== []) {
                $notes = array_merge($manifest->notes, [
                    '恢复预检发现外部修改，拒绝破坏性覆盖: ' . implode(', ', $conflicts),
                ]);
                $blocked = $manifest->withStatus(RunManifest::STATUS_RECOVERY_REQUIRED, $now, null, $notes);
                $this->manifestStore->save($blocked);
                return $blocked;
            }

            $repoRoot = $this->pathGuard->policy()->repoRoot;
            $nextFiles = $manifest->files;
            for ($i = count($nextFiles) - 1; $i >= 0; $i--) {
                $file = $nextFiles[$i];
                if (!$file->applied) {
                    continue;
                }
                $absPath = $this->pathGuard->resolveForWrite($file->path, [$file->path]);
                $this->restoreSingleFile($runId, $file, $absPath, $repoRoot);
                $nextFiles[$i] = $file->withApplied(false);
            }

            $notes = array_merge($manifest->notes, ['中断事务已完成安全恢复并回退到前态']);
            $recovered = $manifest->withStatus(RunManifest::STATUS_ROLLED_BACK, $now, array_values($nextFiles), $notes);
            $this->manifestStore->save($recovered);
            return $recovered;
        } finally {
            $this->writeLock->release();
        }
    }

    public function rollback(string $runId): RollbackResult
    {
        $this->writeLock->acquire('rollback:' . $runId);

        try {
            $manifest = $this->manifestStore->load($runId);
            if ($manifest === null) {
                throw new CrudMcpException(
                    ErrorCode::ROLLBACK_MANIFEST_MISSING,
                    '未找到指定的运行清单',
                    ['run_id' => $runId],
                );
            }

            // 1. 幂等：已回滚则零写入返回
            if ($manifest->status === RunManifest::STATUS_ROLLED_BACK) {
                return new RollbackResult(
                    runId: $runId,
                    status: RollbackResult::STATUS_ALREADY_DONE,
                    restoredFiles: [],
                    removedFiles: [],
                    errorCode: null,
                    conflicts: [],
                    message: '该运行记录已回滚，重复调用零写入跳过',
                );
            }

            $targetPaths = array_map(
                static fn (ManifestFile $file): string => $file->path,
                $manifest->files,
            );

            // 2. 已提交状态拒绝自动源码回滚
            $committedHead = $manifest->committedHead
                ?? $this->baseline->detectCommittedHead($manifest->baseHead, $targetPaths);

            if ($committedHead !== null) {
                $now = gmdate('Y-m-d\TH:i:s\Z');
                $marked = $manifest->withStatus(
                    $manifest->status,
                    $now,
                    null,
                    array_merge($manifest->notes, ['检测到目标变更已进入提交 ' . $committedHead . '，拒绝自动回滚']),
                    $committedHead,
                );
                $this->manifestStore->save($marked);

                return new RollbackResult(
                    runId: $runId,
                    status: RollbackResult::STATUS_REJECTED,
                    restoredFiles: [],
                    removedFiles: [],
                    errorCode: ErrorCode::ROLLBACK_COMMITTED_DENIED,
                    conflicts: $targetPaths,
                    message: '目标变更已提交到 Git 历史，禁止自动源码回滚',
                );
            }

            // 3. 全量预检：任意文件被人工修改/删除/替换，整体拒绝且 0 字节覆盖或删除
            $conflicts = $this->findManualEditConflicts($manifest);
            if ($conflicts !== []) {
                return new RollbackResult(
                    runId: $runId,
                    status: RollbackResult::STATUS_REJECTED,
                    restoredFiles: [],
                    removedFiles: [],
                    errorCode: ErrorCode::ROLLBACK_MANUAL_EDIT,
                    conflicts: $conflicts,
                    message: '检测到目标文件存在人工修改，整体拒绝回滚（0 字节覆盖/删除）',
                );
            }

            // 4. 全部预检通过，逆序按 before 快照安全恢复
            $repoRoot = $this->pathGuard->policy()->repoRoot;
            $restoredFiles = [];
            $removedFiles = [];
            $nextFiles = $manifest->files;

            for ($i = count($nextFiles) - 1; $i >= 0; $i--) {
                $file = $nextFiles[$i];
                if (!$file->applied) {
                    continue;
                }
                $absPath = $this->pathGuard->resolveForWrite($file->path, [$file->path]);
                if ($file->beforeExists) {
                    $this->restoreSingleFile($runId, $file, $absPath, $repoRoot);
                    $restoredFiles[] = $file->path;
                } else {
                    $this->writer->remove($absPath, $repoRoot);
                    $removedFiles[] = $file->path;
                }
                $nextFiles[$i] = $file->withApplied(false);
            }

            $now = gmdate('Y-m-d\TH:i:s\Z');
            $rolledBack = $manifest->withStatus(RunManifest::STATUS_ROLLED_BACK, $now, array_values($nextFiles));
            $this->manifestStore->save($rolledBack);

            return new RollbackResult(
                runId: $runId,
                status: RollbackResult::STATUS_ROLLED_BACK,
                restoredFiles: $restoredFiles,
                removedFiles: $removedFiles,
                errorCode: null,
                conflicts: [],
                message: '已安全回滚全部受管文件',
            );
        } finally {
            $this->writeLock->release();
        }
    }

    /**
     * @param list<CandidateFile> $changes
     * @param list<string>        $writeSet
     *
     * @return list<ManifestFile>
     */
    private function buildManifestFiles(string $runId, array $changes, array $writeSet): array
    {
        $entries = [];
        foreach ($changes as $change) {
            $absPath = $this->pathGuard->resolveForWrite($change->path, $writeSet);
            $beforeExists = is_file($absPath);
            $beforeSha256 = null;
            $beforeSnapshot = null;

            if ($beforeExists) {
                $beforeContent = @file_get_contents($absPath);
                if (!is_string($beforeContent)) {
                    throw new CrudMcpException(
                        ErrorCode::TX_APPLY_FAILED,
                        '无法读取目标文件前态内容',
                        ['path' => $change->path],
                    );
                }
                $beforeSha256 = hash('sha256', $beforeContent);
                $beforeSnapshot = $this->manifestStore->writeSnapshot($runId, 'before', $change->path, $beforeContent);
            }

            $afterSha256 = null;
            $afterSnapshot = null;
            if ($change->action !== PlannedFile::ACTION_DELETE && $change->content !== null) {
                $afterSha256 = hash('sha256', $change->content);
                $afterSnapshot = $this->manifestStore->writeSnapshot($runId, 'after', $change->path, $change->content);
            }

            $entries[] = new ManifestFile(
                path: $change->path,
                action: $change->action,
                beforeExists: $beforeExists,
                beforeSha256: $beforeSha256,
                beforeSnapshot: $beforeSnapshot,
                afterSha256: $afterSha256,
                afterSnapshot: $afterSnapshot,
                applied: false,
            );
        }

        return $entries;
    }

    /**
     * @param list<CandidateFile> $changes
     * @param list<string>        $writeSet
     */
    private function executeWrites(RunManifest $manifest, array $changes, array $writeSet): RunManifest
    {
        $repoRoot = $this->pathGuard->policy()->repoRoot;
        $files = $manifest->files;
        $current = $manifest;

        try {
            foreach ($changes as $index => $change) {
                $this->failureHook->beforeWrite($change->path, $index);
                $absPath = $this->pathGuard->resolveForWrite($change->path, $writeSet);

                if ($change->action === PlannedFile::ACTION_DELETE) {
                    $this->writer->remove($absPath, $repoRoot);
                } elseif ($change->content !== null) {
                    $this->writer->write($absPath, $change->content);
                }

                $files[$index] = $files[$index]->withApplied(true);
                $current = $current->withStatus(RunManifest::STATUS_APPLYING, gmdate('Y-m-d\TH:i:s\Z'), array_values($files));
                $this->manifestStore->save($current);

                $this->failureHook->afterWrite($change->path, $index);
            }

            return $current;
        } catch (Throwable $error) {
            $this->compensatePartialApply($current, $error);
        }
    }

    private function compensatePartialApply(RunManifest $manifest, Throwable $cause): never
    {
        $repoRoot = $this->pathGuard->policy()->repoRoot;
        $files = $manifest->files;

        try {
            for ($i = count($files) - 1; $i >= 0; $i--) {
                $file = $files[$i];
                if (!$file->applied) {
                    continue;
                }
                $this->failureHook->beforeCompensate($file->path);
                $absPath = $this->pathGuard->resolveForWrite($file->path, [$file->path]);
                $this->restoreSingleFile($manifest->runId, $file, $absPath, $repoRoot);
                $files[$i] = $file->withApplied(false);
            }

            $failed = $manifest->withStatus(
                RunManifest::STATUS_FAILED,
                gmdate('Y-m-d\TH:i:s\Z'),
                array_values($files),
                array_merge($manifest->notes, ['写入失败并已完成补偿回退: ' . $cause->getMessage()]),
            );
            $this->manifestStore->save($failed);

            throw new CrudMcpException(
                ErrorCode::TX_APPLY_FAILED,
                '事务写入中途失败，已安全补偿全部已写入文件: ' . $cause->getMessage(),
                ['run_id' => $manifest->runId],
                $cause,
            );
        } catch (CrudMcpException $already) {
            if ($already->errorCode === ErrorCode::TX_APPLY_FAILED) {
                throw $already;
            }
            $this->markRecoveryRequired($manifest, array_values($files), $already);
        } catch (Throwable $compError) {
            $this->markRecoveryRequired($manifest, array_values($files), $compError);
        }
    }

    /**
     * @param list<ManifestFile> $files
     */
    private function markRecoveryRequired(RunManifest $manifest, array $files, Throwable $compError): never
    {
        $marked = $manifest->withStatus(
            RunManifest::STATUS_RECOVERY_REQUIRED,
            gmdate('Y-m-d\TH:i:s\Z'),
            $files,
            array_merge($manifest->notes, ['补偿失败，需要执行恢复: ' . $compError->getMessage()]),
        );
        $this->manifestStore->save($marked);

        throw new CrudMcpException(
            ErrorCode::TX_RECOVERY_REQUIRED,
            '事务写入及自动补偿均失败，已标记 recovery_required: ' . $compError->getMessage(),
            ['run_id' => $manifest->runId],
            $compError,
        );
    }

    private function restoreSingleFile(string $runId, ManifestFile $file, string $absPath, string $repoRoot): void
    {
        if ($file->beforeExists) {
            if ($file->beforeSnapshot === null) {
                throw new CrudMcpException(
                    ErrorCode::ROLLBACK_FAILED,
                    '缺少前态快照，无法恢复文件',
                    ['run_id' => $runId, 'path' => $file->path],
                );
            }
            $original = $this->manifestStore->readSnapshot($runId, $file->beforeSnapshot);
            $this->writer->write($absPath, $original);
            return;
        }

        $this->writer->remove($absPath, $repoRoot);
    }

    private function matchesAfterState(RunManifest $manifest): bool
    {
        foreach ($manifest->files as $file) {
            $absPath = $this->pathGuard->resolveForRead($file->path);
            if ($file->action === PlannedFile::ACTION_DELETE) {
                if (is_file($absPath)) {
                    return false;
                }
                continue;
            }
            if (!is_file($absPath)) {
                return false;
            }
            $hash = hash_file('sha256', $absPath);
            if ($hash === false || $hash !== $file->afterSha256) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return list<string>
     */
    private function findManualEditConflicts(RunManifest $manifest): array
    {
        $conflicts = [];
        foreach ($manifest->files as $file) {
            if (!$file->applied) {
                continue;
            }
            $absPath = $this->pathGuard->resolveForWrite($file->path, [$file->path]);
            if ($file->action === PlannedFile::ACTION_DELETE) {
                if (is_file($absPath)) {
                    $conflicts[] = $file->path;
                }
                continue;
            }
            if (!is_file($absPath)) {
                $conflicts[] = $file->path;
                continue;
            }
            $currentHash = hash_file('sha256', $absPath);
            if ($currentHash === false || $currentHash !== $file->afterSha256) {
                $conflicts[] = $file->path;
            }
        }

        return $conflicts;
    }

    /**
     * @return list<string>
     */
    private function findRecoveryConflicts(RunManifest $manifest): array
    {
        $conflicts = [];
        foreach ($manifest->files as $file) {
            if (!$file->applied) {
                continue;
            }
            $absPath = $this->pathGuard->resolveForRead($file->path);
            $exists = is_file($absPath);
            $currentHash = $exists ? hash_file('sha256', $absPath) : null;

            $matchesAfter = $file->action === PlannedFile::ACTION_DELETE
                ? !$exists
                : ($exists && $currentHash === $file->afterSha256);

            $matchesBefore = $file->beforeExists
                ? ($exists && $currentHash === $file->beforeSha256)
                : !$exists;

            if (!$matchesAfter && !$matchesBefore) {
                $conflicts[] = $file->path;
            }
        }

        return $conflicts;
    }

    private function generateRunId(): string
    {
        return 'run-' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(4));
    }
}
