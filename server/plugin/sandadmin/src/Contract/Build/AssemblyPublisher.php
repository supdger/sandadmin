<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract\Build;

use Sandadmin\Contract\SourceHash;

/**
 * 不可变 assembly 原子发布、校验与回退。
 *
 * @phpstan-type PointerPayload array{contract_version: string, release_id: string, release_dir: string, manifest_sha256: string, previous_release_id: string|null, activated_at: string}
 */
final class AssemblyPublisher
{
    private const POINTER_PREFIX = '// <assembly-pointer> ';

    /**
     * 校验候选目录并原子切换激活指针。
     * @return PointerPayload
     */
    public static function activate(
        string $candidateDir,
        string $assemblyRoot,
        string $pointerFile,
        ?string $expectedPrevious = null,
        ?string $signingSecret = null,
        bool $requireSignature = false,
    ): array {
        $manifest = AssemblyManifest::verifyDirectory($candidateDir, $signingSecret, null, $requireSignature);
        $releaseId = is_string($manifest['release_id'] ?? null) ? $manifest['release_id'] : '';
        if ($releaseId === '') {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 清单缺少 release_id');
        }

        $current = self::readPointer($pointerFile);
        $currentId = $current['release_id'] ?? null;
        if ($expectedPrevious !== null) {
            $observed = $currentId ?? '';
            if ($observed !== $expectedPrevious) {
                throw new \RuntimeException(
                    "ASSEMBLY_MISMATCH: 当前激活代次为 {$observed}，与期望前置代次 {$expectedPrevious} 不一致",
                );
            }
        }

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
            if (!rename($normCandidate, $releaseDir)) {
                throw new \RuntimeException('无法原子发布代次目录：' . $releaseDir);
            }
        }

        $manifestHash = SourceHash::hashFile($releaseDir . '/' . AssemblyManifest::MANIFEST_FILE);
        $pointer = [
            'contract_version' => AssemblyManifest::CONTRACT_VERSION,
            'release_id' => $releaseId,
            'release_dir' => $releaseDir,
            'manifest_sha256' => $manifestHash,
            'previous_release_id' => $currentId !== $releaseId ? $currentId : ($current['previous_release_id'] ?? null),
            'activated_at' => gmdate('c'),
        ];

        self::writePointerAtomic($pointerFile, $pointer);

        return $pointer;
    }

    /**
     * 原子回退到上一版或指定历史不可变代次。
     * @return PointerPayload
     */
    public static function rollback(
        string $assemblyRoot,
        string $pointerFile,
        ?string $targetRelease = null,
        ?string $signingSecret = null,
        bool $requireSignature = false,
    ): array {
        $current = self::readPointer($pointerFile);
        if ($current === null) {
            throw new \RuntimeException('ASSEMBLY_MISMATCH: 当前不存在激活指针，无法回退');
        }

        $releaseId = $targetRelease ?? $current['previous_release_id'];
        if ($releaseId === null || $releaseId === '') {
            throw new \RuntimeException('ASSEMBLY_MISMATCH: 没有可回退的历史装配代次');
        }

        $releaseDir = rtrim($assemblyRoot, '/') . '/releases/' . $releaseId;
        AssemblyManifest::verifyDirectory($releaseDir, $signingSecret, null, $requireSignature);
        $manifestHash = SourceHash::hashFile($releaseDir . '/' . AssemblyManifest::MANIFEST_FILE);

        $pointer = [
            'contract_version' => AssemblyManifest::CONTRACT_VERSION,
            'release_id' => $releaseId,
            'release_dir' => $releaseDir,
            'manifest_sha256' => $manifestHash,
            'previous_release_id' => $current['release_id'],
            'activated_at' => gmdate('c'),
        ];

        self::writePointerAtomic($pointerFile, $pointer);

        return $pointer;
    }

    /**
     * 纯数据读取激活指针（支持 .json 与 .php，绝不动态 require）。
     * @return PointerPayload|null
     */
    public static function readPointer(string $pointerFile): ?array
    {
        if (!is_file($pointerFile)) {
            return null;
        }
        $raw = @file_get_contents($pointerFile);
        if ($raw === false || trim($raw) === '') {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 激活指针文件不可读或为空：' . $pointerFile);
        }

        $jsonText = null;
        if (str_ends_with(strtolower($pointerFile), '.php')) {
            foreach (explode("\n", $raw) as $line) {
                if (str_starts_with($line, self::POINTER_PREFIX)) {
                    $jsonText = substr($line, strlen(self::POINTER_PREFIX));
                    break;
                }
            }
        } else {
            $jsonText = $raw;
        }

        if ($jsonText === null) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 激活指针格式非法：' . $pointerFile);
        }

        $decoded = json_decode($jsonText, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 激活指针 JSON 解析失败：' . $pointerFile);
        }

        $releaseId = $decoded['release_id'] ?? null;
        $releaseDir = $decoded['release_dir'] ?? null;
        $manifestHash = $decoded['manifest_sha256'] ?? null;
        $previousId = $decoded['previous_release_id'] ?? null;
        $activatedAt = $decoded['activated_at'] ?? null;
        $contractVersion = $decoded['contract_version'] ?? AssemblyManifest::CONTRACT_VERSION;

        if (!is_string($releaseId) || $releaseId === ''
            || !is_string($releaseDir) || $releaseDir === ''
            || !is_string($manifestHash) || $manifestHash === ''
            || !is_string($activatedAt)
            || !is_string($contractVersion)
            || ($previousId !== null && !is_string($previousId))) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 激活指针缺少必需字段：' . $pointerFile);
        }

        return [
            'contract_version' => $contractVersion,
            'release_id' => $releaseId,
            'release_dir' => $releaseDir,
            'manifest_sha256' => $manifestHash,
            'previous_release_id' => $previousId,
            'activated_at' => $activatedAt,
        ];
    }

    /**
     * 校验两个路径位于同一文件系统，禁止跨文件系统降级为逐文件复制。
     */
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

    /**
     * 同目录暂存写入 + 原子 rename 覆盖激活指针。
     * @param PointerPayload $pointer
     */
    private static function writePointerAtomic(string $pointerFile, array $pointer): void
    {
        $pointerDir = dirname($pointerFile);
        if (!is_dir($pointerDir) && !mkdir($pointerDir, 0o755, true) && !is_dir($pointerDir)) {
            throw new \RuntimeException('无法创建指针目录：' . $pointerDir);
        }

        $encoded = json_encode($pointer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new \RuntimeException('激活指针编码失败');
        }

        if (str_ends_with(strtolower($pointerFile), '.php')) {
            $lines = [
                '<?php',
                '',
                'declare(strict_types=1);',
                '',
                self::POINTER_PREFIX . $encoded,
                '',
                'return [',
                "    'contract_version' => " . var_export($pointer['contract_version'], true) . ',',
                "    'release_id' => " . var_export($pointer['release_id'], true) . ',',
                "    'release_dir' => " . var_export($pointer['release_dir'], true) . ',',
                "    'manifest_sha256' => " . var_export($pointer['manifest_sha256'], true) . ',',
                "    'previous_release_id' => " . var_export($pointer['previous_release_id'], true) . ',',
                "    'activated_at' => " . var_export($pointer['activated_at'], true) . ',',
                '];',
                '',
            ];
            $content = implode("\n", $lines);
        } else {
            $content = AssemblyManifest::encodeJson($pointer);
        }

        $stageFile = $pointerDir . '/.' . basename($pointerFile) . '.stage-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if (file_put_contents($stageFile, $content, LOCK_EX) === false) {
            @unlink($stageFile);
            throw new \RuntimeException('无法写入暂存指针文件：' . $stageFile);
        }
        if (!rename($stageFile, $pointerFile)) {
            @unlink($stageFile);
            throw new \RuntimeException('无法原子切换激活指针：' . $pointerFile);
        }
    }
}
