<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Mcp\Dev;

/**
 * 开发落盘安全闸。
 *
 * 只做三件事：登记蓝图对应的写入计划、校验目标仍在公开生成区、确认目标
 * 自登记或上次生成以来没有被人手改过。它不实现多文件回滚，也不向 MCP
 * 客户端暴露「自行确认落盘」工具；真正落盘必须由人类确认台调用。
 *
 * @phpstan-type StatFields array{device: int, inode: int, mtime: int, size: int}
 * @phpstan-type TargetState array{exists: bool, sha256: string|null, device: int|null, inode: int|null, mtime: int|null, size: int|null}
 * @phpstan-type ParentState array{realpath: string, device: int, inode: int}
 * @phpstan-type PlannedFile array{path?: string, kind?: string, preexisting_sha256?: string|null, preexisting_device?: int|null, preexisting_inode?: int|null, preexisting_mtime?: int|null, preexisting_size?: int|null, preexisting_parent_exists?: bool|null, preexisting_parent_realpath?: string|null, preexisting_parent_device?: int|null, preexisting_parent_inode?: int|null}
 * @phpstan-type LedgerEntry array{sha256: string, execution_id: string, written_at: string, device?: int, inode?: int, mtime?: int, size?: int, parent_realpath?: string, parent_device?: int, parent_inode?: int}
 * @phpstan-type LedgerData array{format_version: int, files: array<string, LedgerEntry>}
 * @phpstan-type BackupHandle array{directory: string, backup: string, aside_state: TargetState}
 */
final class DevWriteGuard
{
    private const MAX_WRITE_BYTES = 2097152;

    private readonly FileLockStore $locks;

    public function __construct(
        private readonly string $repoRoot,
        private readonly string $stateDirectory,
    ) {
        $this->locks = new FileLockStore($stateDirectory . '/locks');
    }

    /**
     * 首次写入前持久化登记执行计划。
     *
     * @param list<string> $plannedFiles
     *
     * @return array{execution_id: string, execution_file: string, planned_files: list<string>}
     *
     * @throws WriteGuardException
     */
    public function registerExecution(string $blueprintId, array $plannedFiles, string $actor): array
    {
        $blueprintId = trim($blueprintId);
        $actor = trim($actor);
        if ($blueprintId === '' || $actor === '') {
            throw new WriteGuardException('WRITE_EXECUTION_INVALID', '蓝图编号和登记人都不能为空');
        }
        if ($plannedFiles === []) {
            throw new WriteGuardException('WRITE_EXECUTION_INVALID', '写入计划不能为空');
        }

        $files = [];
        $seen = [];
        foreach ($plannedFiles as $plannedFile) {
            $path = PathPolicy::normalizeRelativePath($plannedFile);
            if (isset($seen[$path])) {
                throw new WriteGuardException('WRITE_EXECUTION_INVALID', '写入计划包含重复路径', ['path' => $path]);
            }
            $seen[$path] = true;
            $kind = PathPolicy::classify($path);
            if ($kind === PathPolicy::KIND_MANUAL) {
                throw new WriteGuardException(
                    'WRITE_OUTSIDE_GENERATED_ZONE',
                    '目标不在公开生成区允许清单内，生成写入已中止；请改蓝图或由人按正常开发流程编辑',
                    ['path' => $path],
                );
            }
            $absolute = $this->absolutePath($path);
            $this->assertWithinRepository($path, $absolute);
            $state = $this->inspectTargetState($absolute, $path);
            $parentState = is_dir(dirname($absolute)) ? $this->parentDirectoryState(dirname($absolute), $path) : null;
            $files[] = [
                'path' => $path,
                'kind' => $kind,
                'preexisting_sha256' => $state['sha256'],
                'preexisting_device' => $state['device'],
                'preexisting_inode' => $state['inode'],
                'preexisting_mtime' => $state['mtime'],
                'preexisting_size' => $state['size'],
                'preexisting_parent_exists' => $parentState !== null,
                'preexisting_parent_realpath' => $parentState['realpath'] ?? null,
                'preexisting_parent_device' => $parentState['device'] ?? null,
                'preexisting_parent_inode' => $parentState['inode'] ?? null,
            ];
        }

        $executionId = 'exec_' . gmdate('Ymd_His') . '_' . bin2hex(random_bytes(6));
        $record = [
            'format_version' => 1,
            'execution_id' => $executionId,
            'blueprint_id' => $blueprintId,
            'actor' => $actor,
            'status' => 'registered',
            'registered_at' => gmdate('c'),
            'planned_files' => $files,
        ];
        $file = $this->stateDirectory . '/executions/' . $executionId . '.json';
        $this->writeJsonAtomic($file, $record);

        return [
            'execution_id' => $executionId,
            'execution_file' => $file,
            'planned_files' => array_keys($seen),
        ];
    }

    /**
     * 在人工确认后写单个生成文件。成功只代表本文件落盘，不保证整批事务。
     *
     * @return array{path: string, sha256: string, bytes: int}
     *
     * @throws WriteGuardException
     */
    public function writeFile(string $executionId, string $relativePath, string $content): array
    {
        if (strlen($content) > self::MAX_WRITE_BYTES) {
            throw new WriteGuardException('WRITE_CONTENT_TOO_LARGE', '单文件内容超过 2MiB 安全上限');
        }
        $path = PathPolicy::normalizeRelativePath($relativePath);
        $execution = $this->readExecution($executionId);
        $planned = null;
        $plannedPaths = [];
        foreach ($execution['planned_files'] as $candidate) {
            $candidatePath = $candidate['path'] ?? null;
            if (is_string($candidatePath)) {
                $plannedPaths[] = $candidatePath;
            }
            if ($candidatePath === $path) {
                $planned = $candidate;
            }
        }
        if ($planned === null) {
            throw new WriteGuardException('WRITE_NOT_REGISTERED', '目标不在本次已登记写入计划内', ['path' => $path]);
        }

        $kind = PathPolicy::classify($path);
        if ($kind === PathPolicy::KIND_MANUAL) {
            throw new WriteGuardException(
                'WRITE_OUTSIDE_GENERATED_ZONE',
                '目标不在公开生成区允许清单内，生成写入已中止；请改蓝图或由人按正常开发流程编辑',
                ['path' => $path],
            );
        }

        $heldLocks = [];
        try {
            $heldLocks[] = $this->locks->acquire('target:' . $path);
            $sharedLock = PathPolicy::sharedLockName($path);
            if ($sharedLock !== null) {
                $heldLocks[] = $this->locks->acquireWaiting($sharedLock);
            }
            $migrationLock = PathPolicy::migrationLockName($path);
            if ($migrationLock !== null) {
                $heldLocks[] = $this->locks->acquireWaiting($migrationLock);
            }
            $heldLocks[] = $this->locks->acquireWaiting('ledger:write-ledger');

            return $this->writeRegisteredFile($executionId, $path, $planned, $content, $plannedPaths);
        } finally {
            foreach (array_reverse($heldLocks) as $lock) {
                $lock->release();
            }
        }
    }

    /**
     * @param PlannedFile $planned
     * @param list<string> $plannedPaths
     *
     * @return array{path: string, sha256: string, bytes: int}
     *
     * @throws WriteGuardException
     */
    private function writeRegisteredFile(
        string $executionId,
        string $path,
        array $planned,
        string $content,
        array $plannedPaths,
    ): array {
        $absolute = $this->absolutePath($path);
        try {
            $this->assertWithinRepository($path, $absolute);
        } catch (WriteGuardException $error) {
            throw $this->boundaryExceptionWithReport($executionId, $path, $content, $error);
        }

        $ledger = $this->readLedger();
        $ledgerEntry = $ledger['files'][$path] ?? null;
        $state = $this->inspectTargetState($absolute, $path);
        $this->assertExpectedTargetState($executionId, $path, $planned, $ledgerEntry, $state, $content);

        $directory = dirname($absolute);
        clearstatcache(true, $directory);
        $registeredParentExists = $planned['preexisting_parent_exists'] ?? null;
        $parentCurrentlyExists = is_dir($directory);
        $appearedParentState = null;
        if ($parentCurrentlyExists) {
            try {
                $appearedParentState = $this->parentDirectoryState($directory, $path);
            } catch (WriteGuardException $error) {
                throw $this->boundaryExceptionWithReport($executionId, $path, $content, $error);
            }
        }
        $trustedAppearedParent = $registeredParentExists === false
            && $parentCurrentlyExists
            && $this->ledgerHasParentEntry($ledger['files'], $appearedParentState);
        if (is_bool($registeredParentExists) && $registeredParentExists !== $parentCurrentlyExists && !$trustedAppearedParent) {
            throw new WriteGuardException(
                'WRITE_PATH_BOUNDARY_CHANGED',
                '登记后目标父目录出现或消失，写入已中止；请人工核对目录后重新登记',
                [
                    'path' => $path,
                    'diff_file' => $this->writeDifferenceReport(
                        $executionId,
                        $path,
                        $state['sha256'],
                        null,
                        $content,
                        '登记后目标父目录出现或消失；为避免读取越界内容，未附当前内容。',
                        false,
                    ),
                ],
            );
        }
        $createdDirectories = $this->ensureTargetDirectory($directory, $path);
        try {
            try {
                $this->assertWithinRepository($path, $absolute);
                $parentSnapshot = $this->parentDirectoryState($directory, $path);
            } catch (WriteGuardException $error) {
                throw $this->boundaryExceptionWithReport($executionId, $path, $content, $error);
            }

            if (!$this->plannedParentMatches($planned, $parentSnapshot) || !$this->ledgerParentMatches($ledgerEntry, $parentSnapshot)) {
                throw new WriteGuardException(
                    'WRITE_PATH_BOUNDARY_CHANGED',
                    '登记或上次生成后目标父目录发生变化，写入已中止；请人工核对目录后重新登记',
                    [
                        'path' => $path,
                        'diff_file' => $this->writeDifferenceReport(
                            $executionId,
                            $path,
                            $state['sha256'],
                            null,
                            $content,
                            '登记或上次生成后目标父目录的真实路径或目录身份发生变化；为避免读取越界内容，未附当前内容。',
                            false,
                        ),
                    ],
                );
            }

            $state = $this->inspectTargetState($absolute, $path);
            $this->assertExpectedTargetState($executionId, $path, $planned, $ledgerEntry, $state, $content);
            $this->assertMigrationWriteAllowed($path, $plannedPaths);

            $sha256 = hash('sha256', $content);
            $this->commitFile($executionId, $path, $absolute, $state, $parentSnapshot, $content, $sha256, $plannedPaths, $ledger);

            return ['path' => $path, 'sha256' => $sha256, 'bytes' => strlen($content)];
        } catch (\Throwable $error) {
            $this->cleanupCreatedDirectories($createdDirectories);
            throw $error;
        }
    }

    /**
     * 新文件只以硬链接独占发布；已有文件先写同目录受控临时文件，复核父目录仍绑定原路径后原子替换。
     * 账本持久化紧随发布完成；若账本写入失败，仅在确认目标仍是本次发布产物且父目录未变时回滚，保证重试可恢复。
     * flock 是协作锁：不承诺阻止绕过锁直接修改同一 inode 的外部进程，也不提供断电事务。
     *
     * @param TargetState $expected
     * @param ParentState $parent
     * @param list<string> $plannedPaths
     * @param LedgerData $ledger
     */
    private function commitFile(
        string $executionId,
        string $path,
        string $absolute,
        array $expected,
        array $parent,
        string $content,
        string $sha256,
        array $plannedPaths,
        array $ledger,
    ): void {
        $directoryHandle = @fopen(dirname($absolute), 'rb');
        if ($directoryHandle === false) {
            throw new WriteGuardException('WRITE_PATH_BOUNDARY_CHANGED', '无法保持目标父目录身份，写入已中止', ['path' => $path]);
        }
        $targetHandle = null;
        $lockedTargetHandle = null;
        $temporary = null;
        /** @var BackupHandle|null $backup */
        $backup = null;
        $published = false;
        try {
            $this->assertCommitParent($executionId, $path, $absolute, $directoryHandle, $parent, $content);
            $beforeCommit = $this->inspectTargetState($absolute, $path);
            if (!$this->sameTargetState($expected, $beforeCommit)) {
                throw $this->manualModificationException(
                    $executionId, $path, $expected['sha256'], $beforeCommit['sha256'], $content,
                    '提交前核验期间目标文件被修改、新增或删除，写入已中止。',
                );
            }
            $this->assertMigrationWriteAllowed($path, $plannedPaths);

            $targetPermissions = null;
            if ($expected['exists']) {
                // r+b 不创建、不截断；这个句柄只用于核验与协作锁，绝不直接写入。
                $lockedTargetHandle = @fopen($absolute, 'r+b');
                if ($lockedTargetHandle === false || !flock($lockedTargetHandle, LOCK_EX | LOCK_NB)) {
                    throw new WriteGuardException('WRITE_TARGET_UNWRITABLE', '无法锁定已有目标，写入已中止', ['path' => $path]);
                }
                $lockedStat = fstat($lockedTargetHandle);
                if ($lockedStat === false) {
                    throw new WriteGuardException('WRITE_TARGET_UNREADABLE', '无法读取锁定目标状态', ['path' => $path]);
                }
                $targetPermissions = $lockedStat['mode'] & 0777;
                $this->assertCommitParent($executionId, $path, $absolute, $directoryHandle, $parent, $content);
                $current = $this->inspectTargetState($absolute, $path);
                if (!$this->sameTargetState($expected, $current)) {
                    throw $this->manualModificationException(
                        $executionId, $path, $expected['sha256'], $current['sha256'], $content,
                        '锁定后目标文件被修改、替换或删除，写入已中止。',
                    );
                }
                $openedState = $this->handleTargetState(
                    $lockedTargetHandle,
                    $path,
                    $this->readHandleContent($lockedTargetHandle, $path),
                );
                if (!$this->sameTargetState($expected, $openedState)) {
                    throw $this->manualModificationException(
                        $executionId, $path, $expected['sha256'], $current['sha256'], $content,
                        '锁定后目标文件被修改、替换或删除，写入已中止。',
                    );
                }
            }

            // 先写同目录受控临时文件；已有目标只在最终复核后原子替换，新目标仍以硬链接独占发布。
            $this->assertCommitParent($executionId, $path, $absolute, $directoryHandle, $parent, $content);
            $temporaryPath = dirname($absolute) . '/.sand-dev-write-' . bin2hex(random_bytes(6)) . '.tmp';
            $targetHandle = @fopen($temporaryPath, 'x+b');
            if ($targetHandle === false) {
                throw new WriteGuardException('WRITE_TARGET_UNWRITABLE', '无法独占创建临时文件', ['path' => $path]);
            }
            $temporary = $temporaryPath;
            $this->assertCommitParent($executionId, $path, $absolute, $directoryHandle, $parent, $content);
            if (!$this->isOwnedTemporary($temporary, $targetHandle)) {
                throw new WriteGuardException('WRITE_TARGET_UNWRITABLE', '临时文件身份发生变化，写入已中止', ['path' => $path]);
            }
            if (($content !== '' && fwrite($targetHandle, $content) !== strlen($content)) || !fflush($targetHandle)) {
                throw new WriteGuardException('WRITE_TARGET_UNWRITABLE', '临时文件写入失败', ['path' => $path]);
            }
            if ($targetPermissions !== null && !@chmod($temporary, $targetPermissions)) {
                throw new WriteGuardException('WRITE_TARGET_UNWRITABLE', '临时文件权限设置失败，写入已中止', ['path' => $path]);
            }
            $this->assertCommitParent($executionId, $path, $absolute, $directoryHandle, $parent, $content);
            if (!$this->isOwnedTemporary($temporary, $targetHandle)) {
                throw new WriteGuardException('WRITE_TARGET_UNWRITABLE', '临时文件身份发生变化，发布已中止', ['path' => $path]);
            }
            $stagedState = $this->handleTargetState(
                $targetHandle,
                $path,
                $this->readHandleContent($targetHandle, $path),
            );
            if ($stagedState['sha256'] !== hash('sha256', $content)) {
                throw new WriteGuardException('WRITE_TARGET_UNWRITABLE', '临时文件内容校验失败，发布已中止', ['path' => $path]);
            }

            if ($expected['exists']) {
                $this->assertCommitParent($executionId, $path, $absolute, $directoryHandle, $parent, $content);
                $current = $this->inspectTargetState($absolute, $path);
                if (!$this->sameTargetState($expected, $current)) {
                    throw $this->manualModificationException(
                        $executionId, $path, $expected['sha256'], $current['sha256'], $content,
                        '原子替换前目标状态发生变化，写入已中止。',
                    );
                }
                if (!is_resource($lockedTargetHandle)) {
                    throw new WriteGuardException('WRITE_TARGET_UNWRITABLE', '目标锁句柄已失效，写入已中止', ['path' => $path]);
                }
                $lockedState = $this->handleTargetState(
                    $lockedTargetHandle,
                    $path,
                    $this->readHandleContent($lockedTargetHandle, $path),
                );
                if (!$this->sameTargetState($expected, $lockedState)) {
                    throw $this->manualModificationException(
                        $executionId, $path, $expected['sha256'], $current['sha256'], $content,
                        '原子替换前目标句柄状态发生变化，写入已中止。',
                    );
                }
                $backup = $this->publishReplacingExistingTarget(
                    $executionId,
                    $path,
                    $absolute,
                    $temporary,
                    $expected,
                    $parent,
                    $directoryHandle,
                    $content,
                );
                $published = true;
                // 此时新内容已经独占发布；临时名是否被外部动过都不再影响账本真实性，只做尽力清理。
                $this->removeOwnedTemporary($temporary, $targetHandle);
                $temporary = null;
            } else {
                // 源和目标同目录；父目录被移走时源路径也失效，link 不会向替代目录发布。
                $this->assertCommitParent($executionId, $path, $absolute, $directoryHandle, $parent, $content);
                if (!@link($temporary, $absolute)) {
                    $this->assertCommitParent($executionId, $path, $absolute, $directoryHandle, $parent, $content);
                    clearstatcache(true, $absolute);
                    if (file_exists($absolute) || is_link($absolute)) {
                        throw new WriteGuardException(
                            'WRITE_UNTRACKED_EXISTING_FILE',
                            '提交前目标位置出现新文件，写入已中止；请人工核对后重新登记',
                            ['path' => $path],
                        );
                    }
                    throw new WriteGuardException('WRITE_TARGET_UNWRITABLE', '目标不支持独占硬链接落盘，写入已中止', ['path' => $path]);
                }
                $published = true;
                if (!$this->removeOwnedTemporary($temporary, $targetHandle)) {
                    throw new WriteGuardException('WRITE_TARGET_UNWRITABLE', '临时文件清理失败，账本未更新', ['path' => $path]);
                }
                $temporary = null;
            }

            $this->assertCommitParent($executionId, $path, $absolute, $directoryHandle, $parent, $content);
            $writtenState = $this->handleTargetState($targetHandle, $path, $this->readHandleContent($targetHandle, $path));
            $current = $this->inspectTargetState($absolute, $path);
            if ($writtenState['sha256'] !== $sha256 || !$this->sameTargetState($writtenState, $current)) {
                throw $this->manualModificationException(
                    $executionId, $path, $sha256, $current['sha256'], $content,
                    '写入后目标身份或内容发生变化，账本未更新。',
                );
            }

            $writtenStat = fstat($targetHandle);
            if ($writtenStat === false) {
                throw new WriteGuardException('WRITE_TARGET_UNREADABLE', '无法读取写入后的句柄状态', ['path' => $path]);
            }

            $this->persistLedgerEntry($ledger, $path, $sha256, $executionId, $this->statFields($writtenStat, $path), $parent);
            $published = false;
            if ($backup !== null) {
                $this->discardAsideOriginal($backup['backup'], $backup['aside_state'], $path);
                @rmdir($backup['directory']);
                $backup = null;
            }
        } catch (\Throwable $error) {
            if ($published && is_resource($targetHandle)) {
                $this->rollbackPublishedFile($absolute, $path, $directoryHandle, $parent, $targetHandle, $sha256, $backup);
            }
            throw $error;
        } finally {
            if ($temporary !== null && is_resource($targetHandle)) {
                $this->removeOwnedTemporary($temporary, $targetHandle);
            }
            if (is_resource($targetHandle)) {
                fclose($targetHandle);
            }
            if (is_resource($lockedTargetHandle)) {
                fclose($lockedTargetHandle);
            }
            fclose($directoryHandle);
        }
    }

    /**
     * 把现有目标先移到独占备份目录，再用硬链接独占放入新内容。
     * 任何并发人工替换最多被移到备份名，绝不被新内容覆盖；目标空档内出现新文件时发布失败。
     * 备份文件保留至账本持久化成功后再清理，以便账本落盘失败时原子恢复原目标。
     *
     * @param TargetState $expected
     * @param ParentState $parent
     * @param resource $directoryHandle
     *
     * @return BackupHandle
     */
    private function publishReplacingExistingTarget(
        string $executionId,
        string $path,
        string $absolute,
        string $temporary,
        array $expected,
        array $parent,
        $directoryHandle,
        string $content,
    ): array {
        $backupDirectory = dirname($absolute) . '/.sand-dev-write-backup-' . bin2hex(random_bytes(6));
        if (!@mkdir($backupDirectory, 0700)) {
            throw new WriteGuardException('WRITE_TARGET_UNWRITABLE', '无法创建独占备份目录，写入已中止', ['path' => $path]);
        }
        $backup = $backupDirectory . '/target';
        $movedAside = false;
        $asideState = null;
        try {
            $this->assertCommitParent($executionId, $path, $absolute, $directoryHandle, $parent, $content);
            if (!@rename($absolute, $backup)) {
                throw new WriteGuardException('WRITE_TARGET_UNWRITABLE', '无法移开现有目标，写入已中止', ['path' => $path]);
            }
            $movedAside = true;
            $asideState = $this->inspectAsideState($backup, $path);
            if (!$this->sameTargetState($expected, $asideState)) {
                throw $this->manualModificationException(
                    $executionId,
                    $path,
                    $expected['sha256'],
                    $asideState['sha256'],
                    $content,
                    '原子替换前目标文件被人工修改、替换或删除，写入已中止。',
                );
            }
            $this->assertCommitParent($executionId, $path, $absolute, $directoryHandle, $parent, $content);
            if (!@link($temporary, $absolute)) {
                clearstatcache(true, $absolute);
                if (file_exists($absolute) || is_link($absolute)) {
                    throw $this->manualModificationException(
                        $executionId,
                        $path,
                        $expected['sha256'],
                        null,
                        $content,
                        '目标空档内出现新文件，写入已中止；人工文件未被覆盖。',
                    );
                }
                throw new WriteGuardException('WRITE_TARGET_UNWRITABLE', '目标不支持独占硬链接替换，写入已中止', ['path' => $path]);
            }
            $movedAside = false;

            return [
                'directory' => $backupDirectory,
                'backup' => $backup,
                'aside_state' => $asideState,
            ];
        } finally {
            if ($movedAside) {
                if ($asideState !== null && $this->restoreAsideTarget($backup, $absolute, $asideState, $path)) {
                    @rmdir($backupDirectory);
                }
            } elseif ($asideState === null) {
                @rmdir($backupDirectory);
            }
        }
    }

    /**
     * @param LedgerData $ledger
     * @param StatFields $writtenStat
     * @param ParentState $parent
     */
    private function persistLedgerEntry(
        array $ledger,
        string $path,
        string $sha256,
        string $executionId,
        array $writtenStat,
        array $parent,
    ): void {
        $ledger['format_version'] = 1;
        $ledger['files'][$path] = [
            'sha256' => $sha256,
            'execution_id' => $executionId,
            'written_at' => gmdate('c'),
            'device' => $writtenStat['device'],
            'inode' => $writtenStat['inode'],
            'mtime' => $writtenStat['mtime'],
            'size' => $writtenStat['size'],
            'parent_realpath' => $parent['realpath'],
            'parent_device' => $parent['device'],
            'parent_inode' => $parent['inode'],
        ];
        $this->writeJsonAtomic($this->stateDirectory . '/write-ledger.json', $ledger);
    }

    /**
     * @param resource $directoryHandle
     * @param ParentState $parent
     * @param resource $targetHandle
     * @param BackupHandle|null $backup
     */
    private function rollbackPublishedFile(
        string $absolute,
        string $path,
        $directoryHandle,
        array $parent,
        $targetHandle,
        string $expectedSha256,
        ?array $backup,
    ): void {
        if (!$this->isCommitParentUnchanged($path, $absolute, $directoryHandle, $parent)) {
            return;
        }
        if (!$this->isOwnedTemporary($absolute, $targetHandle)) {
            return;
        }
        $currentHash = @hash_file('sha256', $absolute);
        if (!is_string($currentHash) || $currentHash !== $expectedSha256) {
            return;
        }
        $publishedStat = fstat($targetHandle);
        if ($publishedStat === false) {
            return;
        }
        try {
            $publishedFields = $this->statFields($publishedStat, $path);
        } catch (WriteGuardException) {
            return;
        }
        /** @var TargetState $publishedState */
        $publishedState = ['exists' => true, 'sha256' => $expectedSha256] + $publishedFields;

        $ownsRollbackDirectory = false;
        $rollbackDirectory = $backup['directory'] ?? dirname($absolute) . '/.sand-dev-write-rollback-' . bin2hex(random_bytes(6));
        if ($backup === null) {
            if (!@mkdir($rollbackDirectory, 0700)) {
                return;
            }
            $ownsRollbackDirectory = true;
        }
        $publishedAside = $rollbackDirectory . '/published';

        // 先把当前路径移开再判断：人工在复核后替换的目标只会被移到受控备份名，绝不会被覆盖或删除。
        if (!@rename($absolute, $publishedAside)) {
            if ($ownsRollbackDirectory) {
                @rmdir($rollbackDirectory);
            }
            return;
        }
        try {
            $asideCurrent = $this->inspectAsideState($publishedAside, $path);
        } catch (WriteGuardException) {
            return;
        }
        if (!$this->sameTargetState($publishedState, $asideCurrent)) {
            if ($this->restoreAsideTarget($publishedAside, $absolute, $asideCurrent, $path) && $ownsRollbackDirectory) {
                @rmdir($rollbackDirectory);
            }
            return;
        }

        if ($backup === null) {
            $this->removeOwnedTemporary($publishedAside, $targetHandle);
            @rmdir($rollbackDirectory);

            return;
        }

        try {
            $backupCurrent = $this->inspectAsideState($backup['backup'], $path);
        } catch (WriteGuardException) {
            $this->restoreAsideTarget($publishedAside, $absolute, $asideCurrent, $path);
            return;
        }
        if (!$this->sameTargetState($backup['aside_state'], $backupCurrent)) {
            $this->restoreAsideTarget($publishedAside, $absolute, $asideCurrent, $path);
            return;
        }
        if (!@link($backup['backup'], $absolute)) {
            clearstatcache(true, $absolute);
            if (file_exists($absolute) || is_link($absolute)) {
                // 空档里出现的人工文件保留在原路径；已移开的生成内容可以安全删除，原文件继续留在备份名。
                $this->removeOwnedTemporary($publishedAside, $targetHandle);
            } else {
                $this->restoreAsideTarget($publishedAside, $absolute, $asideCurrent, $path);
            }
            return;
        }

        $this->removeOwnedTemporary($publishedAside, $targetHandle);
        try {
            $backupAfterLink = $this->inspectAsideState($backup['backup'], $path);
            if ($this->sameTargetState($backup['aside_state'], $backupAfterLink)) {
                @unlink($backup['backup']);
            }
        } catch (WriteGuardException) {
            // 原文件已经恢复；备份清理失败不影响失败路径本身的安全性。
        }
        @rmdir($backup['directory']);
    }

    /**
     * @param resource $directoryHandle
     * @param ParentState $expected
     */
    private function isCommitParentUnchanged(string $path, string $absolute, $directoryHandle, array $expected): bool
    {
        try {
            clearstatcache(true);
            $this->assertWithinRepository($path, $absolute);
            $current = $this->parentDirectoryState(dirname($absolute), $path);
            $opened = fstat($directoryHandle);

            return $opened !== false
                && ($opened['mode'] & 0170000) === 0040000
                && $opened['dev'] === $expected['device']
                && $opened['ino'] === $expected['inode']
                && $this->sameParentState($expected, $current);
        } catch (WriteGuardException) {
            return false;
        }
    }

    /**
     * 创建缺失的目标目录，并按从深到浅顺序返回本次实际新建的目录列表以便失败时清理。
     *
     * @return list<string>
     *
     * @throws WriteGuardException
     */
    private function ensureTargetDirectory(string $directory, string $path): array
    {
        if (is_dir($directory)) {
            return [];
        }
        $missing = [];
        $cursor = $directory;
        while ($cursor !== '' && $cursor !== '/' && !is_dir($cursor)) {
            $missing[] = $cursor;
            $parent = dirname($cursor);
            if ($parent === $cursor) {
                break;
            }
            $cursor = $parent;
        }
        if (!@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new WriteGuardException('WRITE_TARGET_UNWRITABLE', '无法创建目标目录', ['path' => $path]);
        }

        return $missing;
    }

    /** @param list<string> $directories */
    private function cleanupCreatedDirectories(array $directories): void
    {
        foreach ($directories as $directory) {
            @rmdir($directory);
        }
    }

    /** @param TargetState $asideState */
    private function discardAsideOriginal(string $backup, array $asideState, string $path): void
    {
        try {
            $current = $this->inspectTargetState($backup, $path);
            if ($this->sameTargetState($asideState, $current)) {
                @unlink($backup);
            }
        } catch (WriteGuardException) {
            // 备份只用于失败恢复；发布成功后清理失败不改变已发布结果。
        }
    }

    /**
     * 备份里可能是并发人工放入的目录；不能用 inspectTargetState 的“必须普通文件”口径挡住恢复。
     *
     * @return TargetState
     */
    private function inspectAsideState(string $backup, string $path): array
    {
        clearstatcache(true, $backup);
        $stat = @lstat($backup);
        if ($stat === false) {
            return [
                'exists' => false,
                'sha256' => null,
                'device' => null,
                'inode' => null,
                'mtime' => null,
                'size' => null,
            ];
        }
        $fields = $this->statFields($stat, $path);
        $hash = null;
        if (($stat['mode'] & 0170000) === 0100000) {
            $hash = hash_file('sha256', $backup);
            if (!is_string($hash)) {
                throw new WriteGuardException('WRITE_TARGET_UNREADABLE', '备份文件不可读，写入已中止', ['path' => $path]);
            }
        }

        return [
            'exists' => true,
            'sha256' => $hash,
            'device' => $fields['device'],
            'inode' => $fields['inode'],
            'mtime' => $fields['mtime'],
            'size' => $fields['size'],
        ];
    }

    /** @param TargetState $asideState */
    private function restoreAsideTarget(string $backup, string $absolute, array $asideState, string $path): bool
    {
        clearstatcache(true, $absolute);
        if (file_exists($absolute) || is_link($absolute)) {
            return false;
        }
        try {
            $current = $this->inspectAsideState($backup, $path);
        } catch (WriteGuardException) {
            return false;
        }
        if (!$this->sameTargetState($asideState, $current)) {
            return false;
        }
        $stat = @lstat($backup);
        if ($stat === false) {
            return false;
        }
        $type = $stat['mode'] & 0170000;
        if ($type === 0100000) {
            if (!@link($backup, $absolute)) {
                return false;
            }
            @unlink($backup);

            return true;
        }
        // rename 目录不会覆盖普通文件或非空目录；空目录没有文件内容可丢。
        return $type === 0040000 && @rename($backup, $absolute);
    }

    /** @param resource $handle */
    private function removeOwnedTemporary(string $temporary, $handle): bool
    {
        return $this->isOwnedTemporary($temporary, $handle) && @unlink($temporary);
    }

    /** @param resource $handle */
    private function isOwnedTemporary(string $temporary, $handle): bool
    {
        clearstatcache(true, $temporary);
        $current = @lstat($temporary);
        $owned = fstat($handle);

        return $current !== false
            && $owned !== false
            && ($current['mode'] & 0170000) === 0100000
            && ($owned['mode'] & 0170000) === 0100000
            && $current['dev'] === $owned['dev']
            && $current['ino'] === $owned['ino'];
    }

    /** @param resource $handle */
    private function readHandleContent($handle, string $path): string
    {
        $stat = fstat($handle);
        if (
            $stat === false
            || ($stat['mode'] & 0170000) !== 0100000
            || $stat['nlink'] !== 1
            || $stat['size'] > self::MAX_WRITE_BYTES
            || !rewind($handle)
        ) {
            throw new WriteGuardException('WRITE_TARGET_UNWRITABLE', '目标句柄不是可安全读写的独占普通文件', ['path' => $path]);
        }
        $content = stream_get_contents($handle, self::MAX_WRITE_BYTES + 1);
        if (!is_string($content) || strlen($content) > self::MAX_WRITE_BYTES) {
            throw new WriteGuardException('WRITE_TARGET_UNREADABLE', '无法完整读取目标句柄', ['path' => $path]);
        }

        return $content;
    }

    /**
     * @param resource $directoryHandle
     * @param ParentState $expected
     */
    private function assertCommitParent(string $executionId, string $path, string $absolute, $directoryHandle, array $expected, string $content): void
    {
        try {
            clearstatcache(true);
            $this->assertWithinRepository($path, $absolute);
            $current = $this->parentDirectoryState(dirname($absolute), $path);
            $opened = fstat($directoryHandle);
            if (
                $opened === false
                || ($opened['mode'] & 0170000) !== 0040000
                || $opened['dev'] !== $expected['device']
                || $opened['ino'] !== $expected['inode']
                || !$this->sameParentState($expected, $current)
            ) {
                throw new WriteGuardException('WRITE_PATH_BOUNDARY_CHANGED', '提交期间父目录身份发生变化，写入已中止', ['path' => $path]);
            }
            $rechecked = $this->parentDirectoryState(dirname($absolute), $path);
            if (!$this->sameParentState($expected, $rechecked)) {
                throw new WriteGuardException('WRITE_PATH_BOUNDARY_CHANGED', '提交复核期间父目录路径发生移动或替换，写入已中止', ['path' => $path]);
            }
        } catch (WriteGuardException $error) {
            $directory = dirname($absolute);
            if ($error->errorCode === 'WRITE_PATH_INVALID' && !file_exists($directory) && !is_link($directory)) {
                $error = new WriteGuardException('WRITE_PATH_BOUNDARY_CHANGED', '提交复核期间父目录已被移走，写入已中止', ['path' => $path]);
            }
            throw $this->boundaryExceptionWithReport($executionId, $path, $content, $error);
        }
    }

    /**
     * @param resource $handle
     *
     * @return TargetState
     */
    private function handleTargetState($handle, string $path, string|false $content): array
    {
        $stat = fstat($handle);
        if ($stat === false || !is_string($content)) {
            throw new WriteGuardException('WRITE_TARGET_UNREADABLE', '无法读取目标句柄状态', ['path' => $path]);
        }
        if (($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1) {
            throw new WriteGuardException('WRITE_TARGET_UNWRITABLE', '目标必须是没有其他硬链接的普通文件', ['path' => $path]);
        }
        $fields = $this->statFields($stat, $path);

        return ['exists' => true, 'sha256' => hash('sha256', $content)] + $fields;
    }

    /**
     * @param list<string> $plannedPaths
     *
     * @throws WriteGuardException
     */
    private function assertMigrationWriteAllowed(string $path, array $plannedPaths): void
    {
        $details = PathPolicy::migrationDetails($path);
        if ($details === null) {
            return;
        }

        $absoluteDirectory = rtrim($this->repoRoot, '/') . '/' . $details['directory'];
        $candidates = @scandir($absoluteDirectory);
        if ($candidates === false) {
            throw new WriteGuardException('WRITE_TARGET_UNREADABLE', '无法枚举迁移目录，写入已中止', ['path' => $path]);
        }
        foreach ($candidates as $candidateFile) {
            if ($candidateFile === $details['file']) {
                continue;
            }
            $candidate = PathPolicy::migrationDetails($details['directory'] . $candidateFile);
            if (
                $candidate !== null
                && $candidate['version'] === $details['version']
                && $candidate['up_file'] !== $details['up_file']
            ) {
                throw new WriteGuardException(
                    'WRITE_MIGRATION_VERSION_CONFLICT',
                    '同一迁移目录内同四位版本号已存在其他迁移文件，写入已中止',
                    ['path' => $path],
                );
            }
        }
        foreach ($plannedPaths as $plannedPath) {
            if ($plannedPath === $path) {
                continue;
            }
            $planned = PathPolicy::migrationDetails($plannedPath);
            if (
                $planned !== null
                && $planned['directory'] === $details['directory']
                && $planned['version'] === $details['version']
                && $planned['up_file'] !== $details['up_file']
            ) {
                throw new WriteGuardException(
                    'WRITE_MIGRATION_VERSION_CONFLICT',
                    '同一写入计划内同四位版本号存在不同迁移文件，写入已中止',
                    ['path' => $path],
                );
            }
        }

        if ($details['direction'] === 'down') {
            $upRelativePath = $details['directory'] . $details['up_file'];
            $upAbsolute = rtrim($this->repoRoot, '/') . '/' . $upRelativePath;
            $upExists = is_file($upAbsolute) && !is_link($upAbsolute);
            if (!$upExists && !in_array($upRelativePath, $plannedPaths, true)) {
                throw new WriteGuardException(
                    'WRITE_MIGRATION_PAIR_MISSING',
                    '回退迁移必须与同 stem 的升级迁移配对写入，写入已中止',
                    ['path' => $path],
                );
            }
        }
    }

    /**
     * @param PlannedFile $planned
     * @param LedgerEntry|null $ledgerEntry
     * @param TargetState $state
     *
     * @throws WriteGuardException
     */
    private function assertExpectedTargetState(
        string $executionId,
        string $path,
        array $planned,
        ?array $ledgerEntry,
        array $state,
        string $content,
    ): void {
        $ledgerHash = $ledgerEntry['sha256'] ?? null;
        $exists = $state['exists'];
        $currentHash = $state['sha256'];

        if (PathPolicy::isMigrationPath($path) && $exists) {
            throw new WriteGuardException(
                'WRITE_MIGRATION_IMMUTABLE',
                '迁移文件落盘后不可覆盖；请使用新的迁移编号',
                ['path' => $path],
            );
        }
        if ($exists && $ledgerHash === null) {
            throw new WriteGuardException(
                'WRITE_LEDGER_RECORD_MISSING',
                '目标文件已存在但缺少可信生成账本记录，写入已中止；绝不重新登记覆盖',
                ['path' => $path],
            );
        }
        if (!$exists && $ledgerHash !== null) {
            throw $this->manualModificationException(
                $executionId,
                $path,
                $ledgerHash,
                null,
                $content,
                '生成文件上次生成后已被删除。',
            );
        }
        $registeredHash = $planned['preexisting_sha256'] ?? null;
        if ($exists && $registeredHash === null) {
            throw new WriteGuardException(
                'WRITE_UNTRACKED_EXISTING_FILE',
                '登记时目标不存在，但现在已有文件；为避免覆盖人工成果，写入已中止',
                [
                    'path' => $path,
                    'diff_file' => $this->writeDifferenceReport(
                        $executionId,
                        $path,
                        null,
                        $currentHash,
                        $content,
                        '登记后目标位置出现新文件。',
                    ),
                ],
            );
        }
        if (!$exists && $registeredHash !== null) {
            throw $this->manualModificationException(
                $executionId,
                $path,
                $registeredHash,
                null,
                $content,
                '登记后目标文件被删除。',
            );
        }
        if ($exists && $currentHash !== $registeredHash) {
            throw $this->manualModificationException(
                $executionId,
                $path,
                $registeredHash,
                $currentHash,
                $content,
                '登记后目标文件内容发生变化。',
            );
        }
        if ($exists && $currentHash !== $ledgerHash) {
            throw $this->manualModificationException(
                $executionId,
                $path,
                $ledgerHash,
                $currentHash,
                $content,
                '生成文件上次生成后内容发生变化。',
            );
        }
        if ($exists && !$this->plannedStatMatches($planned, $state)) {
            throw $this->manualModificationException(
                $executionId,
                $path,
                $registeredHash,
                $currentHash,
                $content,
                '登记后目标文件的 inode、mtime 或大小发生变化。',
            );
        }
        if ($exists && !$this->ledgerStatMatches($ledgerEntry, $state)) {
            throw $this->manualModificationException(
                $executionId,
                $path,
                $ledgerHash,
                $currentHash,
                $content,
                '上次生成后目标文件的 inode、mtime 或大小发生变化。',
            );
        }
    }

    /**
     * @param PlannedFile $planned
     * @param TargetState $state
     */
    private function plannedStatMatches(array $planned, array $state): bool
    {
        $device = $planned['preexisting_device'] ?? null;
        $inode = $planned['preexisting_inode'] ?? null;
        $mtime = $planned['preexisting_mtime'] ?? null;
        $size = $planned['preexisting_size'] ?? null;
        if (!is_int($device) || !is_int($inode) || !is_int($mtime) || !is_int($size)) {
            return true;
        }

        return $state['device'] === $device
            && $state['inode'] === $inode
            && $state['mtime'] === $mtime
            && $state['size'] === $size;
    }

    /**
     * @param PlannedFile $planned
     * @param ParentState $parentState
     */
    private function plannedParentMatches(array $planned, array $parentState): bool
    {
        $realpath = $planned['preexisting_parent_realpath'] ?? null;
        $device = $planned['preexisting_parent_device'] ?? null;
        $inode = $planned['preexisting_parent_inode'] ?? null;
        if (!is_string($realpath) || !is_int($device) || !is_int($inode)) {
            return true;
        }

        return $parentState['realpath'] === $realpath
            && $parentState['device'] === $device
            && $parentState['inode'] === $inode;
    }

    /**
     * @param array<string, LedgerEntry> $entries
     * @param ParentState $parentState
     */
    private function ledgerHasParentEntry(array $entries, array $parentState): bool
    {
        foreach ($entries as $entry) {
            $realpath = $entry['parent_realpath'] ?? null;
            $device = $entry['parent_device'] ?? null;
            $inode = $entry['parent_inode'] ?? null;
            if (
                is_string($realpath)
                && is_int($device)
                && is_int($inode)
                && $realpath === $parentState['realpath']
                && $device === $parentState['device']
                && $inode === $parentState['inode']
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param LedgerEntry|null $ledgerEntry
     * @param ParentState $parentState
     */
    private function ledgerParentMatches(?array $ledgerEntry, array $parentState): bool
    {
        if ($ledgerEntry === null) {
            return true;
        }
        $realpath = $ledgerEntry['parent_realpath'] ?? null;
        $device = $ledgerEntry['parent_device'] ?? null;
        $inode = $ledgerEntry['parent_inode'] ?? null;
        if (!is_string($realpath) || !is_int($device) || !is_int($inode)) {
            return true;
        }

        return $parentState['realpath'] === $realpath
            && $parentState['device'] === $device
            && $parentState['inode'] === $inode;
    }

    /**
     * @param LedgerEntry|null $ledgerEntry
     * @param TargetState $state
     */
    private function ledgerStatMatches(?array $ledgerEntry, array $state): bool
    {
        if ($ledgerEntry === null) {
            return true;
        }
        $device = $ledgerEntry['device'] ?? null;
        $inode = $ledgerEntry['inode'] ?? null;
        $mtime = $ledgerEntry['mtime'] ?? null;
        $size = $ledgerEntry['size'] ?? null;
        if (!is_int($device) || !is_int($inode) || !is_int($mtime) || !is_int($size)) {
            return true;
        }

        return $state['device'] === $device
            && $state['inode'] === $inode
            && $state['mtime'] === $mtime
            && $state['size'] === $size;
    }

    /** @throws WriteGuardException */
    private function manualModificationException(
        string $executionId,
        string $path,
        ?string $expectedHash,
        ?string $observedHash,
        string $content,
        string $reason,
    ): WriteGuardException {
        return new WriteGuardException(
            'WRITE_MANUAL_MODIFICATION_DETECTED',
            $reason . '绝不静默覆盖；请查看差异后人工处理',
            [
                'path' => $path,
                'diff_file' => $this->writeDifferenceReport($executionId, $path, $expectedHash, $observedHash, $content, $reason),
            ],
        );
    }

    /** @throws WriteGuardException */
    private function boundaryExceptionWithReport(
        string $executionId,
        string $path,
        string $content,
        WriteGuardException $cause,
    ): WriteGuardException {
        return new WriteGuardException(
            $cause->errorCode,
            $cause->getMessage(),
            [
                'path' => $path,
                'diff_file' => $this->writeDifferenceReport(
                    $executionId,
                    $path,
                    null,
                    null,
                    $content,
                    $cause->getMessage() . '；为避免读取越界内容，未附当前内容。',
                    false,
                ),
            ],
        );
    }

    /**
     * @return TargetState
     *
     * @throws WriteGuardException
     */
    private function inspectTargetState(string $absolute, string $relativePath): array
    {
        clearstatcache(true, $absolute);
        if (is_link($absolute)) {
            throw new WriteGuardException('WRITE_PATH_INVALID', '目标文件不能是符号链接', ['path' => $relativePath]);
        }
        $stat = @lstat($absolute);
        if ($stat === false) {
            return [
                'exists' => false,
                'sha256' => null,
                'device' => null,
                'inode' => null,
                'mtime' => null,
                'size' => null,
            ];
        }
        if (!is_file($absolute)) {
            throw new WriteGuardException('WRITE_TARGET_UNWRITABLE', '目标路径不是普通文件，写入已中止', ['path' => $relativePath]);
        }
        $fields = $this->statFields($stat, $relativePath);
        $hash = hash_file('sha256', $absolute);
        if (!is_string($hash)) {
            throw new WriteGuardException('WRITE_TARGET_UNREADABLE', '目标文件不可读，写入已中止', ['path' => $relativePath]);
        }

        return [
            'exists' => true,
            'sha256' => $hash,
            'device' => $fields['device'],
            'inode' => $fields['inode'],
            'mtime' => $fields['mtime'],
            'size' => $fields['size'],
        ];
    }

    /**
     * @param TargetState $left
     * @param TargetState $right
     */
    private function sameTargetState(array $left, array $right): bool
    {
        return $left['exists'] === $right['exists']
            && $left['sha256'] === $right['sha256']
            && $left['device'] === $right['device']
            && $left['inode'] === $right['inode']
            && $left['mtime'] === $right['mtime']
            && $left['size'] === $right['size'];
    }

    /**
     * @param ParentState $left
     * @param ParentState $right
     */
    private function sameParentState(array $left, array $right): bool
    {
        return $left['realpath'] === $right['realpath']
            && $left['device'] === $right['device']
            && $left['inode'] === $right['inode'];
    }

    /**
     * @return ParentState
     *
     * @throws WriteGuardException
     */
    private function parentDirectoryState(string $directory, string $relativePath): array
    {
        $root = realpath($this->repoRoot);
        if (!is_string($root)) {
            throw new WriteGuardException('WRITE_PATH_INVALID', '仓库根目录不可解析');
        }
        if (is_link($directory)) {
            throw new WriteGuardException('WRITE_PATH_INVALID', '目标父目录不能是符号链接', ['path' => $relativePath]);
        }
        $resolvedParent = realpath($directory);
        if (!is_string($resolvedParent) || ($resolvedParent !== $root && !str_starts_with($resolvedParent, $root . '/'))) {
            throw new WriteGuardException('WRITE_PATH_INVALID', '目标父目录越过仓库根目录', ['path' => $relativePath]);
        }
        $stat = @lstat($directory);
        if ($stat === false) {
            throw new WriteGuardException('WRITE_PATH_INVALID', '目标父目录不可读取', ['path' => $relativePath]);
        }
        $fields = $this->statFields($stat, $relativePath);

        return [
            'realpath' => $resolvedParent,
            'device' => $fields['device'],
            'inode' => $fields['inode'],
        ];
    }

    /**
     * @param array<array-key, mixed> $stat
     *
     * @return StatFields
     *
     * @throws WriteGuardException
     */
    private function statFields(array $stat, string $relativePath): array
    {
        $device = $stat['dev'] ?? null;
        $inode = $stat['ino'] ?? null;
        $mtime = $stat['mtime'] ?? null;
        $size = $stat['size'] ?? null;
        if (!is_int($device) || !is_int($inode) || !is_int($mtime) || !is_int($size)) {
            throw new WriteGuardException('WRITE_TARGET_UNREADABLE', '目标文件状态不可读取', ['path' => $relativePath]);
        }

        return ['device' => $device, 'inode' => $inode, 'mtime' => $mtime, 'size' => $size];
    }

    /** @throws WriteGuardException */
    private function assertWithinRepository(string $relativePath, string $absolutePath): void
    {
        $root = realpath($this->repoRoot);
        if (!is_string($root)) {
            throw new WriteGuardException('WRITE_PATH_INVALID', '仓库根目录不可解析');
        }
        if (is_link($absolutePath)) {
            throw new WriteGuardException('WRITE_PATH_INVALID', '目标文件不能是符号链接', ['path' => $relativePath]);
        }
        $cursor = $root;
        $parts = explode('/', dirname($relativePath));
        foreach ($parts as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            $cursor .= '/' . $part;
            if (!file_exists($cursor) && !is_link($cursor)) {
                continue;
            }
            if (is_link($cursor)) {
                throw new WriteGuardException('WRITE_PATH_INVALID', '目标路径不能穿过符号链接', ['path' => $relativePath]);
            }
            $resolved = realpath($cursor);
            if (!is_string($resolved) || ($resolved !== $root && !str_starts_with($resolved, $root . '/'))) {
                throw new WriteGuardException('WRITE_PATH_INVALID', '目标路径越过仓库根目录', ['path' => $relativePath]);
            }
        }
    }

    private function absolutePath(string $relativePath): string
    {
        return rtrim($this->repoRoot, '/') . '/' . $relativePath;
    }

    /**
     * @return array{execution_id: string, planned_files: list<PlannedFile>}
     *
     * @throws WriteGuardException
     */
    private function readExecution(string $executionId): array
    {
        if (preg_match('/^exec_[0-9]{8}_[0-9]{6}_[0-9a-f]{12}$/', $executionId) !== 1) {
            throw new WriteGuardException('WRITE_EXECUTION_NOT_FOUND', '执行登记编号非法');
        }
        $file = $this->stateDirectory . '/executions/' . $executionId . '.json';
        $decoded = $this->readJsonObject($file);
        if (($decoded['execution_id'] ?? null) !== $executionId || !isset($decoded['planned_files']) || !is_array($decoded['planned_files'])) {
            throw new WriteGuardException('WRITE_EXECUTION_INVALID', '执行登记文件损坏');
        }

        /** @var array{execution_id: string, planned_files: list<PlannedFile>} $decoded */
        return $decoded;
    }

    /**
     * @return array{format_version: int, files: array<string, LedgerEntry>}
     *
     * @throws WriteGuardException
     */
    private function readLedger(): array
    {
        $file = $this->stateDirectory . '/write-ledger.json';
        if (!is_file($file)) {
            return ['format_version' => 1, 'files' => []];
        }
        $decoded = $this->readJsonObject($file);
        if (!isset($decoded['files']) || !is_array($decoded['files'])) {
            throw new WriteGuardException('WRITE_LEDGER_INVALID', '生成哈希账本损坏');
        }
        $files = [];
        foreach ($decoded['files'] as $path => $entry) {
            if (!is_string($path) || !is_array($entry)) {
                throw new WriteGuardException('WRITE_LEDGER_INVALID', '生成哈希账本条目损坏');
            }
            $sha256 = $entry['sha256'] ?? null;
            $entryExecutionId = $entry['execution_id'] ?? null;
            $writtenAt = $entry['written_at'] ?? null;
            if (
                !is_string($sha256)
                || preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1
                || !is_string($entryExecutionId)
                || !is_string($writtenAt)
            ) {
                throw new WriteGuardException('WRITE_LEDGER_INVALID', '生成哈希账本条目字段损坏');
            }
            $ledgerEntry = [
                'sha256' => $sha256,
                'execution_id' => $entryExecutionId,
                'written_at' => $writtenAt,
            ];
            foreach (['device', 'inode', 'mtime', 'size', 'parent_device', 'parent_inode'] as $statKey) {
                $value = $entry[$statKey] ?? null;
                if ($value !== null && !is_int($value)) {
                    throw new WriteGuardException('WRITE_LEDGER_INVALID', '生成哈希账本文件状态字段损坏');
                }
                if (is_int($value)) {
                    $ledgerEntry[$statKey] = $value;
                }
            }
            $parentRealpath = $entry['parent_realpath'] ?? null;
            if ($parentRealpath !== null && !is_string($parentRealpath)) {
                throw new WriteGuardException('WRITE_LEDGER_INVALID', '生成哈希账本父目录字段损坏');
            }
            if (is_string($parentRealpath)) {
                $ledgerEntry['parent_realpath'] = $parentRealpath;
            }
            $files[$path] = $ledgerEntry;
        }

        return ['format_version' => 1, 'files' => $files];
    }

    /** @return array<string, mixed> */
    private function readJsonObject(string $file): array
    {
        $content = is_file($file) ? file_get_contents($file) : false;
        if (!is_string($content)) {
            throw new WriteGuardException('WRITE_STATE_UNREADABLE', '状态文件不可读', ['path' => $file]);
        }
        $decoded = json_decode($content, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new WriteGuardException('WRITE_STATE_INVALID', '状态文件不是合法 JSON 对象', ['path' => $file]);
        }
        $object = [];
        foreach ($decoded as $key => $value) {
            if (!is_string($key)) {
                throw new WriteGuardException('WRITE_STATE_INVALID', '状态文件包含非字符串键', ['path' => $file]);
            }
            $object[$key] = $value;
        }

        return $object;
    }

    /** @param array<string, mixed> $data */
    private function writeJsonAtomic(string $file, array $data): void
    {
        $directory = dirname($file);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new WriteGuardException('WRITE_STATE_UNWRITABLE', '无法创建状态目录', ['path' => $directory]);
        }
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            throw new WriteGuardException('WRITE_STATE_UNWRITABLE', '状态内容无法编码');
        }
        $temporary = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($temporary, $json . "\n", LOCK_EX) === false || !rename($temporary, $file)) {
            @unlink($temporary);
            throw new WriteGuardException('WRITE_STATE_UNWRITABLE', '状态文件写入失败', ['path' => $file]);
        }
    }

    /** @throws WriteGuardException */
    private function writeDifferenceReport(
        string $executionId,
        string $path,
        ?string $expectedHash,
        ?string $observedHash,
        string $proposedContent,
        string $reason = '目标内容发生变化。',
        bool $includeCurrentContent = true,
    ): string {
        $safeName = preg_replace('/[^A-Za-z0-9_.-]+/', '_', $path);
        if (!is_string($safeName)) {
            $safeName = 'target';
        }
        $file = $this->stateDirectory . '/diffs/' . $executionId . '/' . $safeName . '.diff.txt';
        $directory = dirname($file);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new WriteGuardException('WRITE_STATE_UNWRITABLE', '无法写入差异报告', ['path' => $directory]);
        }
        $absolute = $this->absolutePath($path);
        $current = $includeCurrentContent && is_file($absolute) && !is_link($absolute) ? file_get_contents($absolute) : false;
        $currentLines = is_string($current) ? preg_split('/\r?\n/', $current) ?: [] : [];
        $proposedLines = preg_split('/\r?\n/', $proposedContent) ?: [];
        $firstDifference = '文件不存在或内容为空';
        if (!$includeCurrentContent) {
            $firstDifference = '路径边界异常；为避免读取越界内容，未附当前内容差异。';
        } else {
            $max = max(count($currentLines), count($proposedLines));
            for ($index = 0; $index < $max; $index++) {
                $before = $currentLines[$index] ?? '<缺失>';
                $after = $proposedLines[$index] ?? '<缺失>';
                if ($before !== $after) {
                    $firstDifference = '第 ' . ($index + 1) . " 行\n- 当前: " . $before . "\n+ 拟写: " . $after;
                    break;
                }
            }
        }
        $report = implode("\n", [
            'path: ' . $path,
            'reason: ' . $reason,
            'expected_sha256: ' . ($expectedHash ?? '<none>'),
            'actual_sha256: ' . ($observedHash ?? '<missing>'),
            'safety: 不要强制覆盖；先由人工核对差异，再决定重新登记或手工合并。',
            '',
            $firstDifference,
            '',
        ]);
        if (file_put_contents($file, $report, LOCK_EX) === false) {
            throw new WriteGuardException('WRITE_STATE_UNWRITABLE', '差异报告写入失败', ['path' => $file]);
        }

        return $file;
    }
}
