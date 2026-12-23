<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Mcp\Dev;

/**
 * 开发落盘安全闸。
 *
 * 只做三件事：登记蓝图对应的写入计划、校验目标仍在生成区、确认目标
 * 自登记或上次生成以来没有被人手改过。它不实现多文件回滚，也不向 MCP
 * 客户端暴露「自行确认落盘」工具；真正落盘必须由人类确认台调用。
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
                    '目标位于手写区，生成写入已中止；请改蓝图或由人按正常开发流程编辑',
                    ['path' => $path],
                );
            }
            $absolute = $this->absolutePath($path);
            $files[] = [
                'path' => $path,
                'kind' => $kind,
                'preexisting_sha256' => is_file($absolute) ? hash_file('sha256', $absolute) : null,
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
        foreach ($execution['planned_files'] as $candidate) {
            if (($candidate['path'] ?? null) === $path) {
                $planned = $candidate;
                break;
            }
        }
        if ($planned === null) {
            throw new WriteGuardException('WRITE_NOT_REGISTERED', '目标不在本次已登记写入计划内', ['path' => $path]);
        }

        $kind = PathPolicy::classify($path);
        if ($kind === PathPolicy::KIND_MANUAL) {
            throw new WriteGuardException(
                'WRITE_OUTSIDE_GENERATED_ZONE',
                '目标位于手写区，生成写入已中止；请改蓝图或由人按正常开发流程编辑',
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

            return $this->writeRegisteredFile($executionId, $path, $planned, $content);
        } finally {
            foreach (array_reverse($heldLocks) as $lock) {
                $lock->release();
            }
        }
    }

    /**
     * @param array{path?: string, preexisting_sha256?: string|null} $planned
     *
     * @return array{path: string, sha256: string, bytes: int}
     *
     * @throws WriteGuardException
     */
    private function writeRegisteredFile(string $executionId, string $path, array $planned, string $content): array
    {
        $absolute = $this->absolutePath($path);
        $this->assertWithinRepository($path, $absolute);
        $ledger = $this->readLedger();
        $ledgerHash = $ledger['files'][$path]['sha256'] ?? null;
        $exists = is_file($absolute);
        $currentHash = null;
        if ($exists) {
            $hash = hash_file('sha256', $absolute);
            if (!is_string($hash)) {
                throw new WriteGuardException('WRITE_TARGET_UNREADABLE', '目标文件不可读，写入已中止', ['path' => $path]);
            }
            $currentHash = $hash;
        }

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
            throw new WriteGuardException(
                'WRITE_MANUAL_MODIFICATION_DETECTED',
                '生成文件上次生成后已被删除，写入已中止；请人工确认差异后处理',
                ['path' => $path, 'diff_file' => $this->writeDifferenceReport($executionId, $path, $ledgerHash, null, $content)],
            );
        }
        $registeredHash = $planned['preexisting_sha256'] ?? null;
        if ($exists && $registeredHash === null) {
            throw new WriteGuardException(
                'WRITE_UNTRACKED_EXISTING_FILE',
                '登记时目标不存在，但现在已有文件；为避免覆盖人工成果，写入已中止',
                ['path' => $path],
            );
        }
        if (!$exists && $registeredHash !== null) {
            throw new WriteGuardException(
                'WRITE_MANUAL_MODIFICATION_DETECTED',
                '登记后目标文件被删除，写入已中止；请人工确认差异后处理',
                ['path' => $path, 'diff_file' => $this->writeDifferenceReport($executionId, $path, $registeredHash, null, $content)],
            );
        }
        if ($exists && $currentHash !== $registeredHash) {
            throw new WriteGuardException(
                'WRITE_MANUAL_MODIFICATION_DETECTED',
                '登记后目标文件发生变化，可能被人手修改，写入已中止；请查看差异后人工处理',
                ['path' => $path, 'diff_file' => $this->writeDifferenceReport($executionId, $path, $registeredHash, $currentHash, $content)],
            );
        }
        if ($exists && $currentHash !== $ledgerHash) {
            throw new WriteGuardException(
                'WRITE_MANUAL_MODIFICATION_DETECTED',
                '生成文件上次生成后被人手修改，写入已中止；请查看差异后人工处理',
                ['path' => $path, 'diff_file' => $this->writeDifferenceReport($executionId, $path, $ledgerHash, $currentHash, $content)],
            );
        }

        $directory = dirname($absolute);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new WriteGuardException('WRITE_TARGET_UNWRITABLE', '无法创建目标目录', ['path' => $path]);
        }
        $temporary = $directory . '/.sand-dev-write-' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($temporary, $content, LOCK_EX) === false) {
            throw new WriteGuardException('WRITE_TARGET_UNWRITABLE', '临时文件写入失败', ['path' => $path]);
        }
        if (!rename($temporary, $absolute)) {
            @unlink($temporary);
            throw new WriteGuardException('WRITE_TARGET_UNWRITABLE', '目标文件替换失败', ['path' => $path]);
        }

        $sha256 = hash('sha256', $content);
        $ledger['format_version'] = 1;
        $ledger['files'][$path] = [
            'sha256' => $sha256,
            'execution_id' => $executionId,
            'written_at' => gmdate('c'),
        ];
        $this->writeJsonAtomic($this->stateDirectory . '/write-ledger.json', $ledger);

        return ['path' => $path, 'sha256' => $sha256, 'bytes' => strlen($content)];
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
            if (!file_exists($cursor)) {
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
     * @return array{execution_id: string, planned_files: list<array{path?: string, preexisting_sha256?: string|null}>}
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

        /** @var array{execution_id: string, planned_files: list<array{path?: string, preexisting_sha256?: string|null}>} $decoded */
        return $decoded;
    }

    /**
     * @return array{format_version: int, files: array<string, array{sha256: string, execution_id: string, written_at: string}>}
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
            $files[$path] = [
                'sha256' => $sha256,
                'execution_id' => $entryExecutionId,
                'written_at' => $writtenAt,
            ];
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
    private function writeDifferenceReport(string $executionId, string $path, ?string $expectedHash, ?string $observedHash, string $proposedContent): string
    {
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
        $current = is_file($absolute) ? file_get_contents($absolute) : false;
        $currentLines = is_string($current) ? preg_split('/\r?\n/', $current) ?: [] : [];
        $proposedLines = preg_split('/\r?\n/', $proposedContent) ?: [];
        $firstDifference = '文件不存在或内容为空';
        $max = max(count($currentLines), count($proposedLines));
        for ($index = 0; $index < $max; $index++) {
            $before = $currentLines[$index] ?? '<缺失>';
            $after = $proposedLines[$index] ?? '<缺失>';
            if ($before !== $after) {
                $firstDifference = '第 ' . ($index + 1) . " 行\n- 当前: " . $before . "\n+ 拟写: " . $after;
                break;
            }
        }
        $report = implode("\n", [
            'path: ' . $path,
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
