<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract\Build;

use Sandadmin\Contract\SourceHash;

/**
 * 不可变 assembly 原子发布、校验与回退。
 * 发布和回退共用同一个 fencing 租约；代次比较与指针切换都在租约复核后的临界区内完成。
 *
 * @phpstan-type PointerPayload array{contract_version: string, release_id: string, manifest_sha256: string, previous_release_id: string|null, activated_at: string}
 */
final class AssemblyPublisher
{
    public const POINTER_FILE = 'current.json';
    public const PENDING_COMMIT_FILE = '.publish/pending-commit.json';

    /** 编译制品随包装配根；必须位于 Webman 配置递归扫描树之外。 */
    public static function defaultRoot(string $serverRoot): string
    {
        return rtrim($serverRoot, '/') . '/assembly';
    }

    /** 统一指针位置：<assemblyRoot>/current.json。 */
    public static function pointerFile(string $assemblyRoot): string
    {
        return rtrim($assemblyRoot, '/') . '/' . self::POINTER_FILE;
    }

    /** 发布提交意图文件：<assemblyRoot>/.publish/pending-commit.json。 */
    public static function pendingCommitFile(string $assemblyRoot): string
    {
        return rtrim($assemblyRoot, '/') . '/' . self::PENDING_COMMIT_FILE;
    }

    /**
     * 读取未完成的发布提交意图；不存在返回 null，损坏则 fail-closed 抛异常。
     * @return array{previous_release_id: string|null, target_release_id: string, target_manifest_sha256: string}|null
     */
    public static function readPendingCommit(string $assemblyRoot): ?array
    {
        $file = self::pendingCommitFile($assemblyRoot);
        if (!is_file($file)) {
            return null;
        }
        if (is_link($file)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 发布提交意图禁止符号链接');
        }
        $raw = @file_get_contents($file);
        if (!is_string($raw) || trim($raw) === '') {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 发布提交意图不可读或为空');
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 发布提交意图 JSON 解析失败');
        }
        $previous = $decoded['previous_release_id'] ?? null;
        $target = $decoded['target_release_id'] ?? null;
        $targetHash = $decoded['target_manifest_sha256'] ?? null;
        if (($previous !== null && (!is_string($previous) || !self::validReleaseId($previous)))
            || !is_string($target) || !self::validReleaseId($target)
            || !is_string($targetHash) || preg_match('/^[a-f0-9]{64}$/', $targetHash) !== 1) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 发布提交意图字段非法');
        }

        return [
            'previous_release_id' => $previous,
            'target_release_id' => $target,
            'target_manifest_sha256' => $targetHash,
        ];
    }

    /** 构建、发布、指针解析与回退共用同一代次标识规则。 */
    public static function validReleaseId(string $releaseId): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{2,63}$/', $releaseId) === 1;
    }

    /**
     * 校验候选目录并原子切换激活指针。
     * 若 applyRuntimeArtifacts 为 true，在最终提交临界区内先持久化提交意图、
     * 再原子落盘目标代次的运行期契约产物、最后原子切换指针并清理意图文件。
     *
     * @param (\Closure(string, string): void)|null $beforePointerSwitch 测试钩子：写完现役文件后、切换指针前触发
     * @return PointerPayload
     */
    public static function activate(
        string $candidateDir,
        string $assemblyRoot,
        string $pointerFile,
        ?string $expectedPrevious = null,
        ?AssemblyVerification $verification = null,
        ?AssemblyPublishLease $lease = null,
        bool $applyRuntimeArtifacts = false,
        ?\Closure $beforePointerSwitch = null,
    ): array {
        self::assertPointerLocation($assemblyRoot, $pointerFile);
        $verification ??= new AssemblyVerification();
        $manifest = AssemblyManifest::verifyDirectory($candidateDir, $verification);
        $releaseId = is_string($manifest['release_id'] ?? null) ? $manifest['release_id'] : '';
        if (!self::validReleaseId($releaseId)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 清单 release_id 非法');
        }

        $ownLease = $lease === null;
        $lease ??= AssemblyPublishLease::acquire($assemblyRoot);
        try {
            AssemblyPublishLease::assertValid($lease);
            $current = self::readPointer($pointerFile);
            $currentId = $current['release_id'] ?? null;
            self::assertExpectedPrevious($currentId, $expectedPrevious);

            $releasesDir = rtrim($assemblyRoot, '/') . '/releases';
            if (!is_dir($releasesDir) && !mkdir($releasesDir, 0o755, true) && !is_dir($releasesDir)) {
                throw new \RuntimeException('无法创建发布目录：' . $releasesDir);
            }

            $releaseDir = $releasesDir . '/' . $releaseId;
            $normCandidate = rtrim($candidateDir, '/');
            if ($normCandidate !== $releaseDir) {
                self::assertSameDevice($normCandidate, $releasesDir);
                if (is_dir($releaseDir)) {
                    throw new \RuntimeException("ASSEMBLY_MISMATCH: 代次 {$releaseId} 已发布，禁止覆盖不可变目录");
                }
                AssemblyPublishLease::assertValid($lease);
                if (!rename($normCandidate, $releaseDir)) {
                    throw new \RuntimeException('无法原子发布代次目录：' . $releaseDir);
                }
            }

            $targetBackup = null;
            $repoRoot = null;
            if ($applyRuntimeArtifacts) {
                $backupFile = $releaseDir . '/runtime-backup.json';
                if (!is_file($backupFile)) {
                    throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 目标代次缺少运行期产物快照 runtime-backup.json');
                }
                $serverRoot = $verification->serverRoot ?? self::inferServerRoot($assemblyRoot);
                if ($serverRoot === null) {
                    throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 同步运行期产物快照需要 serverRoot');
                }
                $repoRoot = dirname(str_replace('\\', '/', $serverRoot));
                $targetBackup = self::readRuntimeBackupFile($backupFile, $repoRoot);
                $targetBackup->assertComplete();
            }

            $manifestHash = SourceHash::hashFile($releaseDir . '/' . AssemblyManifest::MANIFEST_FILE);
            $pointer = self::pointerPayload(
                $releaseId,
                $manifestHash,
                $currentId !== $releaseId ? $currentId : ($current['previous_release_id'] ?? null),
            );

            $lease->beginCommit();
            try {
                $beforeCommit = self::readPointer($pointerFile);
                $beforeCommitId = $beforeCommit['release_id'] ?? null;
                if ($beforeCommitId !== $currentId) {
                    throw new \RuntimeException('ASSEMBLY_MISMATCH: 发布临界区内前置代次发生变化');
                }
                self::assertExpectedPrevious($beforeCommitId, $expectedPrevious);

                if ($targetBackup !== null) {
                    $previousBackup = RuntimeArtifactBackup::capture((string) $repoRoot, $targetBackup->paths());
                    $pendingFile = self::pendingCommitFile($assemblyRoot);
                    self::writeJsonAtomic($pendingFile, [
                        'previous_release_id' => $currentId,
                        'target_release_id' => $releaseId,
                        'target_manifest_sha256' => $manifestHash,
                        'started_at' => gmdate('c'),
                    ]);
                    try {
                        $targetBackup->restore();
                        if ($beforePointerSwitch !== null) {
                            $beforePointerSwitch->__invoke($releaseId, $pointerFile);
                        }
                        self::writePointerAtomic($pointerFile, $pointer);
                        @unlink($pendingFile);
                    } catch (\Throwable $error) {
                        $pointerSwitched = false;
                        try {
                            $after = self::readPointer($pointerFile);
                            $pointerSwitched = ($after['release_id'] ?? null) === $releaseId;
                        } catch (\Throwable) {
                            $pointerSwitched = false;
                        }
                        if (!$pointerSwitched) {
                            try {
                                $previousBackup->restore();
                                @unlink($pendingFile);
                            } catch (\Throwable $restoreError) {
                                throw new \RuntimeException(
                                    $error->getMessage() . '；且现役运行期产物恢复失败：' . $restoreError->getMessage(),
                                    0,
                                    $error,
                                );
                            }
                        } else {
                            @unlink($pendingFile);
                        }
                        throw $error;
                    }
                } else {
                    if ($beforePointerSwitch !== null) {
                        $beforePointerSwitch->__invoke($releaseId, $pointerFile);
                    }
                    self::writePointerAtomic($pointerFile, $pointer);
                }

                return $pointer;
            } finally {
                $lease->endCommit();
            }
        } finally {
            if ($ownLease) {
                $lease->release();
            }
        }
    }

    /**
     * 恢复上次被强制终止（如 SIGKILL）中断的发布提交：
     * - 若指针尚未切到目标代次，则按已验签现役代次的 runtime-backup.json 恢复现役产物，
     *   并清理未激活的中断目标目录；
     * - 若指针已切到目标代次，仅清理残留提交意图文件。
     */
    public static function recoverInterruptedCommit(
        string $assemblyRoot,
        string $repoRoot,
        ?AssemblyVerification $verification = null,
        ?AssemblyPublishLease $lease = null,
    ): bool {
        $pending = self::readPendingCommit($assemblyRoot);
        if ($pending === null) {
            return false;
        }
        $ownLease = $lease === null;
        $lease ??= AssemblyPublishLease::acquire($assemblyRoot);
        try {
            $lease->beginCommit();
            try {
                $pending = self::readPendingCommit($assemblyRoot);
                if ($pending === null) {
                    return false;
                }
                $pointerFile = self::pointerFile($assemblyRoot);
                $current = self::readPointer($pointerFile);
                $currentId = $current['release_id'] ?? null;
                $targetId = $pending['target_release_id'];
                $previousId = $pending['previous_release_id'];

                if ($currentId === $targetId) {
                    @unlink(self::pendingCommitFile($assemblyRoot));

                    return true;
                }

                if ($currentId !== null && $previousId === $currentId) {
                    $prevDir = self::releaseDir($assemblyRoot, $currentId);
                    $memberVerification = new AssemblyVerification(
                        trustFile: $verification?->trustFile,
                        requireSignature: $verification !== null && $verification->requireSignature,
                        expectedBuildKind: $verification?->expectedBuildKind,
                    );
                    AssemblyManifest::verifyDirectory($prevDir, $memberVerification);
                    $prevBackupFile = $prevDir . '/runtime-backup.json';
                    if (is_file($prevBackupFile)) {
                        $prevBackup = self::readRuntimeBackupFile($prevBackupFile, $repoRoot);
                        $prevBackup->assertComplete();
                        $prevBackup->restore();
                    }
                }

                if ($targetId !== $currentId) {
                    $candidateDir = rtrim($assemblyRoot, '/') . '/candidates/' . $targetId;
                    if (is_dir($candidateDir)) {
                        self::removeDirectoryTree($candidateDir);
                    }
                    $unactivatedRelease = rtrim($assemblyRoot, '/') . '/releases/' . $targetId;
                    if (is_dir($unactivatedRelease)) {
                        self::removeDirectoryTree($unactivatedRelease);
                    }
                }

                @unlink(self::pendingCommitFile($assemblyRoot));

                return true;
            } finally {
                $lease->endCommit();
            }
        } finally {
            if ($ownLease) {
                $lease->release();
            }
        }
    }

    /**
     * 原子回退到上一版或指定历史不可变代次。
     * @return PointerPayload
     */
    public static function rollback(
        string $assemblyRoot,
        string $pointerFile,
        ?string $targetRelease = null,
        ?AssemblyVerification $verification = null,
        ?AssemblyPublishLease $lease = null,
    ): array {
        self::assertPointerLocation($assemblyRoot, $pointerFile);
        $verification ??= new AssemblyVerification();
        $ownLease = $lease === null;
        $lease ??= AssemblyPublishLease::acquire($assemblyRoot);
        try {
            AssemblyPublishLease::assertValid($lease);
            $current = self::readPointer($pointerFile);
            if ($current === null) {
                throw new \RuntimeException('ASSEMBLY_MISMATCH: 当前不存在激活指针，无法回退');
            }

            $releaseId = $targetRelease ?? $current['previous_release_id'];
            if ($releaseId === null || $releaseId === '' || !self::validReleaseId($releaseId)) {
                throw new \RuntimeException('ASSEMBLY_MISMATCH: 没有可回退的历史装配代次');
            }

            $releaseDir = self::releaseDir($assemblyRoot, $releaseId);
            // 先按目标代次自身验签并核对成员摘要，但不核对当前宿主文件：回退前宿主文件
            // 合法地属于新代次。只有目标成员可信后，才允许读取其中的运行期产物快照。
            $targetArtifactVerification = new AssemblyVerification(
                trustFile: $verification->trustFile,
                expectedPlugins: $verification->expectedPlugins,
                requireSignature: $verification->requireSignature,
                expectedBuildKind: $verification->expectedBuildKind,
                maxConnections: $verification->maxConnections,
                workerProcesses: $verification->workerProcesses,
            );
            AssemblyManifest::verifyDirectory($releaseDir, $targetArtifactVerification);

            /** @var array{0: RuntimeArtifactBackup, 1: RuntimeArtifactBackup}|null $runtimeBackups */
            $runtimeBackups = null;
            $backupFile = $releaseDir . '/runtime-backup.json';
            if (is_file($backupFile)) {
                $serverRoot = $verification->serverRoot ?? self::inferServerRoot($assemblyRoot);
                if ($serverRoot === null) {
                    throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 回退运行期产物快照需要 serverRoot');
                }
                $repoRoot = dirname(str_replace('\\', '/', $serverRoot));
                $raw = @file_get_contents($backupFile);
                $decoded = is_string($raw) ? json_decode($raw, true) : null;
                if (!is_array($decoded)) {
                    throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 运行期产物回退快照不可读或非法');
                }
                $document = [];
                foreach ($decoded as $key => $value) {
                    if (!is_string($key)) {
                        throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 运行期产物回退快照字段名非法');
                    }
                    $document[$key] = $value;
                }
                $rollbackBackup = RuntimeArtifactBackup::fromDocument($repoRoot, $document);
                $rollbackBackup->assertComplete();
                $currentBackup = RuntimeArtifactBackup::capture($repoRoot, $rollbackBackup->paths());
                $runtimeBackups = [$rollbackBackup, $currentBackup];
            }
            if ($runtimeBackups === null) {
                AssemblyManifest::verifyDirectory($releaseDir, $verification);
            }
            $manifestHash = SourceHash::hashFile($releaseDir . '/' . AssemblyManifest::MANIFEST_FILE);

            $pointer = self::pointerPayload($releaseId, $manifestHash, $current['release_id']);

            $lease->beginCommit();
            try {
                $beforeCommit = self::readPointer($pointerFile);
                if ($beforeCommit !== $current) {
                    throw new \RuntimeException('ASSEMBLY_MISMATCH: 回退临界区内当前代次发生变化');
                }

                if ($runtimeBackups !== null) {
                    [$rollbackBackup, $currentBackup] = $runtimeBackups;
                    try {
                        $rollbackBackup->restore();
                        AssemblyManifest::verifyDirectory($releaseDir, $verification);
                        self::writePointerAtomic($pointerFile, $pointer);
                    } catch (\Throwable $error) {
                        try {
                            $currentBackup->restore();
                        } catch (\Throwable $restoreError) {
                            throw new \RuntimeException(
                                $error->getMessage() . '；且现役运行期产物恢复失败：' . $restoreError->getMessage(),
                                0,
                                $error,
                            );
                        }
                        throw $error;
                    }
                } else {
                    self::writePointerAtomic($pointerFile, $pointer);
                }

                return $pointer;
            } finally {
                $lease->endCommit();
            }
        } finally {
            if ($ownLease) {
                $lease->release();
            }
        }
    }

    /** 发行布局下由固定装配位置推导 server 根；自定义装配根必须由调用方显式给 serverRoot。 */
    private static function inferServerRoot(string $assemblyRoot): ?string
    {
        $normalized = rtrim(str_replace('\\', '/', $assemblyRoot), '/');
        $suffix = '/assembly';
        if (!str_ends_with($normalized, $suffix)) {
            return null;
        }

        return substr($normalized, 0, -strlen($suffix));
    }

    /**
     * 纯数据读取统一 JSON 激活指针（绝不动态 require）。
     * @return PointerPayload|null
     */
    public static function readPointer(string $pointerFile): ?array
    {
        if (!is_file($pointerFile)) {
            return null;
        }
        if (is_link($pointerFile) || basename($pointerFile) !== self::POINTER_FILE) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 激活指针位置或类型非法：' . $pointerFile);
        }
        $raw = @file_get_contents($pointerFile);
        if ($raw === false || trim($raw) === '') {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 激活指针文件不可读或为空：' . $pointerFile);
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 激活指针 JSON 解析失败：' . $pointerFile);
        }

        $releaseId = $decoded['release_id'] ?? null;
        $manifestHash = $decoded['manifest_sha256'] ?? null;
        $previousId = $decoded['previous_release_id'] ?? null;
        $activatedAt = $decoded['activated_at'] ?? null;
        $contractVersion = $decoded['contract_version'] ?? null;

        if (!is_string($releaseId) || !self::validReleaseId($releaseId)
            || !is_string($manifestHash) || preg_match('/^[a-f0-9]{64}$/', $manifestHash) !== 1
            || !is_string($activatedAt)
            || $contractVersion !== AssemblyManifest::CONTRACT_VERSION
            || ($previousId !== null && (!is_string($previousId) || !self::validReleaseId($previousId)))) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 激活指针缺少必需字段：' . $pointerFile);
        }

        return [
            'contract_version' => $contractVersion,
            'release_id' => $releaseId,
            'manifest_sha256' => $manifestHash,
            'previous_release_id' => $previousId,
            'activated_at' => $activatedAt,
        ];
    }

    /** 由统一指针位置解析代次目录，不信任指针里的任何路径字段。 */
    public static function releaseDir(string $assemblyRoot, string $releaseId): string
    {
        if (!self::validReleaseId($releaseId)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 激活指针 release_id 非法');
        }
        $rootReal = realpath($assemblyRoot);
        if (!is_string($rootReal)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配根目录不存在');
        }

        return str_replace('\\', '/', $rootReal) . '/releases/' . $releaseId;
    }

    /** @param PointerPayload $current */
    public static function releaseDirFromPointer(string $assemblyRoot, array $current): string
    {
        return self::releaseDir($assemblyRoot, $current['release_id']);
    }

    private static function assertExpectedPrevious(?string $currentId, ?string $expectedPrevious): void
    {
        if ($expectedPrevious === null) {
            return;
        }
        $observed = $currentId ?? '';
        if ($observed !== $expectedPrevious) {
            throw new \RuntimeException(
                "ASSEMBLY_MISMATCH: 当前激活代次为 {$observed}，与期望前置代次 {$expectedPrevious} 不一致",
            );
        }
    }

    private static function assertPointerLocation(string $assemblyRoot, string $pointerFile): void
    {
        $expected = self::pointerFile($assemblyRoot);
        if (str_replace('\\', '/', $pointerFile) !== str_replace('\\', '/', $expected)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 激活指针必须位于 <assemblyRoot>/current.json');
        }
    }

    /** 校验两个路径位于同一文件系统，禁止跨文件系统降级为逐文件复制。 */
    private static function assertSameDevice(string $sourcePath, string $targetDir): void
    {
        $sourceStat = @stat($sourcePath);
        $targetStat = @stat($targetDir);
        if ($sourceStat === false || $targetStat === false) {
            throw new \RuntimeException('无法检查文件系统设备号，拒绝切换');
        }
        if ($sourceStat['dev'] !== $targetStat['dev']) {
            throw new \RuntimeException('ASSEMBLY_MISMATCH: 候选目录与发布目录不在同一文件系统，拒绝降级复制');
        }
    }

    /** @return PointerPayload */
    private static function pointerPayload(string $releaseId, string $manifestHash, ?string $previousId): array
    {
        return [
            'contract_version' => AssemblyManifest::CONTRACT_VERSION,
            'release_id' => $releaseId,
            'manifest_sha256' => $manifestHash,
            'previous_release_id' => $previousId,
            'activated_at' => gmdate('c'),
        ];
    }

    /**
     * 同目录暂存写入 + 原子 rename 覆盖激活指针。
     * @param PointerPayload $pointer
     */
    private static function writePointerAtomic(string $pointerFile, array $pointer): void
    {
        self::writeJsonAtomic($pointerFile, $pointer);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function writeJsonAtomic(string $targetFile, array $payload): void
    {
        $targetDir = dirname($targetFile);
        if (!is_dir($targetDir) && !mkdir($targetDir, 0o755, true) && !is_dir($targetDir)) {
            throw new \RuntimeException('无法创建目录：' . $targetDir);
        }

        $content = AssemblyManifest::encodeJson($payload);
        $stageFile = $targetDir . '/.' . basename($targetFile) . '.stage-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if (file_put_contents($stageFile, $content, LOCK_EX) === false) {
            @unlink($stageFile);
            throw new \RuntimeException('无法写入暂存文件：' . $stageFile);
        }
        if (!rename($stageFile, $targetFile)) {
            @unlink($stageFile);
            throw new \RuntimeException('无法原子替换文件：' . $targetFile);
        }
    }

    private static function readRuntimeBackupFile(string $backupFile, string $repoRoot): RuntimeArtifactBackup
    {
        $raw = @file_get_contents($backupFile);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 运行期产物快照不可读或非法');
        }
        $document = [];
        foreach ($decoded as $key => $value) {
            if (!is_string($key)) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 运行期产物快照字段名非法');
            }
            $document[$key] = $value;
        }

        return RuntimeArtifactBackup::fromDocument($repoRoot, $document);
    }

    private static function removeDirectoryTree(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        $entries = scandir($dir);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $dir . '/' . $entry;
                if (is_dir($path) && !is_link($path)) {
                    self::removeDirectoryTree($path);
                } else {
                    @chmod($path, 0o644);
                    @unlink($path);
                }
            }
        }
        @chmod($dir, 0o755);
        @rmdir($dir);
    }
}
