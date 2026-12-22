<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Contract\Build\ContractBuild;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;

/**
 * 文件持久化不可变 assembly 端口。
 * 候选 release 先完整落盘并逐项校验，激活只原子替换同目录指针文件；
 * 指针与发布锁都在共享文件系统中，进程退出后仍可恢复，不使用进程内存态。
 */
final class FileAssemblyPort implements AssemblyPort
{
    public function __construct(private readonly string $assemblyDir)
    {
    }

    public static function forWorkDir(string $workDir): self
    {
        return new self($workDir . '/assembly');
    }

    public function currentReleaseId(): ?string
    {
        $file = $this->assemblyDir . '/active-release';
        if (!is_file($file)) {
            return null;
        }
        $raw = file_get_contents($file);
        if (!is_string($raw)) {
            return null;
        }
        $release = trim($raw);

        return $release === '' ? null : $release;
    }

    public function buildCandidate(string $repoRoot): AssemblyReceipt
    {
        $render = ContractBuild::build($repoRoot, write: false, compareExisting: false);
        if ($render['result'] !== 'ok') {
            return new AssemblyReceipt(
                false,
                null,
                $this->currentReleaseId(),
                null,
                false,
                array_merge($render['problems'], $render['conflicts']),
                ErrorCodeRegistry::ASSEMBLY_INTEGRITY_FAILED,
            );
        }
        $contents = $render['artifact_contents'] ?? [];
        if ($contents === []) {
            return new AssemblyReceipt(false, null, $this->currentReleaseId(), null, false, ['contract artifact render is empty'], ErrorCodeRegistry::ASSEMBLY_INTEGRITY_FAILED);
        }

        $plugins = $this->pluginMembers($repoRoot . '/server/plugin');
        $artifactHashes = [];
        foreach ($contents as $rel => $content) {
            $artifactHashes[$rel] = hash('sha256', $content);
        }
        ksort($artifactHashes);
        ksort($plugins);
        $manifestDraft = [
            'schema' => 1,
            'source_hash' => $render['source_hash'],
            'artifacts' => $artifactHashes,
            'plugins' => $plugins,
        ];
        $encodedDraft = json_encode($manifestDraft, JSON_UNESCAPED_SLASHES);
        if (!is_string($encodedDraft)) {
            return new AssemblyReceipt(false, null, $this->currentReleaseId(), null, false, ['assembly manifest encoding failed'], ErrorCodeRegistry::ASSEMBLY_INTEGRITY_FAILED);
        }
        $releaseId = 'rel-' . substr(hash('sha256', $encodedDraft), 0, 32);
        $manifest = ['release_id' => $releaseId] + $manifestDraft;
        $encodedManifest = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (!is_string($encodedManifest)) {
            return new AssemblyReceipt(false, null, $this->currentReleaseId(), null, false, ['assembly manifest encoding failed'], ErrorCodeRegistry::ASSEMBLY_INTEGRITY_FAILED);
        }
        $manifestSha = hash('sha256', $encodedManifest);
        $releaseDir = $this->assemblyDir . '/releases/' . $releaseId;
        $problems = [];
        if (!$this->materializeRelease($releaseDir, $contents, $encodedManifest, $problems)) {
            return new AssemblyReceipt(false, null, $this->currentReleaseId(), null, false, $problems, ErrorCodeRegistry::ASSEMBLY_INTEGRITY_FAILED);
        }
        $verifyProblems = $this->verifyRelease($releaseId);
        if ($verifyProblems !== []) {
            return new AssemblyReceipt(false, null, $this->currentReleaseId(), null, false, $verifyProblems, ErrorCodeRegistry::ASSEMBLY_INTEGRITY_FAILED);
        }

        return new AssemblyReceipt(true, $releaseId, $this->currentReleaseId(), $manifestSha);
    }

    public function activate(string $releaseId, ?string $expectedPrevious): AssemblyReceipt
    {
        $lock = $this->acquirePublisherLock();
        try {
            $current = $this->currentReleaseId();
            if ($current !== $expectedPrevious) {
                return new AssemblyReceipt(false, null, $current, null, false, ['activation generation mismatch: expected=' . ($expectedPrevious ?? 'null') . ' current=' . ($current ?? 'null')], ErrorCodeRegistry::ASSEMBLY_MISMATCH);
            }
            $problems = $this->verifyRelease($releaseId);
            if ($problems !== []) {
                return new AssemblyReceipt(false, null, $current, null, false, $problems, ErrorCodeRegistry::ASSEMBLY_INTEGRITY_FAILED);
            }
            $this->writePointer($releaseId);

            return new AssemblyReceipt(true, $releaseId, $current, $this->manifestSha($releaseId), true);
        } finally {
            $this->releasePublisherLock($lock);
        }
    }

    public function rollbackTo(?string $previousReleaseId): AssemblyReceipt
    {
        $lock = $this->acquirePublisherLock();
        try {
            $current = $this->currentReleaseId();
            if ($previousReleaseId !== null) {
                $problems = $this->verifyRelease($previousReleaseId);
                if ($problems !== []) {
                    return new AssemblyReceipt(false, null, $current, null, false, $problems, ErrorCodeRegistry::ASSEMBLY_INTEGRITY_FAILED);
                }
            }
            $this->writePointer($previousReleaseId ?? '');

            return new AssemblyReceipt(true, $previousReleaseId, $current, $previousReleaseId !== null ? $this->manifestSha($previousReleaseId) : null, true);
        } finally {
            $this->releasePublisherLock($lock);
        }
    }

    /**
     * 读取 release 中某插件的成员与内容身份；不存在返回 null。
     *
     * @return array{manifest_sha256: string, content_sha256: string}|null
     */
    public function releasePluginState(string $releaseId, string $app): ?array
    {
        $manifest = $this->readManifest($releaseId);
        if (!is_array($manifest) || !is_array($manifest['plugins'] ?? null)) {
            return null;
        }
        $entry = $manifest['plugins'][$app] ?? null;
        if (!is_array($entry)
            || !is_string($entry['manifest_sha256'] ?? null)
            || !is_string($entry['content_sha256'] ?? null)) {
            return null;
        }

        return [
            'manifest_sha256' => $entry['manifest_sha256'],
            'content_sha256' => $entry['content_sha256'],
        ];
    }

    /**
     * @param array<string, string> $contents
     * @param list<string> $problems
     */
    private function materializeRelease(string $releaseDir, array $contents, string $encodedManifest, array &$problems): bool
    {
        $problems = [];
        if (is_dir($releaseDir)) {
            return true;
        }
        $tmp = $releaseDir . '.tmp-' . bin2hex(random_bytes(4));
        if (!mkdir($tmp . '/artifacts', 0750, true) && !is_dir($tmp . '/artifacts')) {
            $problems[] = 'cannot create assembly candidate directory: ' . $tmp;

            return false;
        }
        foreach ($contents as $rel => $content) {
            $target = $tmp . '/artifacts/' . $this->safeRelativePath($rel);
            $parent = dirname($target);
            if (!is_dir($parent) && !mkdir($parent, 0750, true) && !is_dir($parent)) {
                $problems[] = 'cannot create assembly artifact directory: ' . $parent;
                $this->removeTree($tmp);

                return false;
            }
            if (file_put_contents($target, $content, LOCK_EX) === false) {
                $problems[] = 'cannot write assembly artifact: ' . $rel;
                $this->removeTree($tmp);

                return false;
            }
        }
        if (file_put_contents($tmp . '/assembly-manifest.json', $encodedManifest, LOCK_EX) === false) {
            $problems[] = 'cannot write assembly manifest';
            $this->removeTree($tmp);

            return false;
        }
        if (!rename($tmp, $releaseDir)) {
            $problems[] = 'cannot atomically commit assembly candidate: ' . $releaseDir;
            $this->removeTree($tmp);

            return false;
        }

        return true;
    }

    /** @return list<string> */
    private function verifyRelease(string $releaseId): array
    {
        if (preg_match('/^rel-[a-f0-9]{32}$/', $releaseId) !== 1) {
            return ['invalid assembly release_id: ' . $releaseId];
        }
        $dir = $this->assemblyDir . '/releases/' . $releaseId;
        $manifest = $this->readManifest($releaseId);
        if (!is_dir($dir) || !is_array($manifest)) {
            return ['assembly release missing or manifest unreadable: ' . $releaseId];
        }
        if (($manifest['release_id'] ?? null) !== $releaseId) {
            return ['assembly manifest release_id does not match directory: ' . $releaseId];
        }
        $problems = [];
        $artifacts = is_array($manifest['artifacts'] ?? null) ? $manifest['artifacts'] : [];
        foreach ($artifacts as $rel => $sha) {
            if (!is_string($rel) || !is_string($sha)) {
                $problems[] = 'assembly manifest artifact entry is invalid';

                continue;
            }
            $file = $dir . '/artifacts/' . $this->safeRelativePath($rel);
            $actual = is_file($file) ? hash_file('sha256', $file) : false;
            if (!is_string($actual) || !hash_equals($sha, $actual)) {
                $problems[] = 'assembly artifact integrity failed: ' . $rel;
            }
        }
        if ($problems === []) {
            $expectedRelease = 'rel-' . substr(hash('sha256', (string) json_encode([
                'schema' => 1,
                'source_hash' => $manifest['source_hash'] ?? '',
                'artifacts' => $manifest['artifacts'] ?? [],
                'plugins' => $manifest['plugins'] ?? [],
            ], JSON_UNESCAPED_SLASHES)), 0, 32);
            if ($expectedRelease !== $releaseId) {
                $problems[] = 'assembly release identity does not match manifest digest: ' . $releaseId;
            }
        }

        return $problems;
    }

    /** @return array<string, mixed>|null */
    private function readManifest(string $releaseId): ?array
    {
        $file = $this->assemblyDir . '/releases/' . $releaseId . '/assembly-manifest.json';
        $raw = is_file($file) ? file_get_contents($file) : false;
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        if (!is_array($decoded) || array_is_list($decoded)) {
            return null;
        }
        $manifest = [];
        foreach ($decoded as $key => $value) {
            if (!is_string($key)) {
                return null;
            }
            $manifest[$key] = $value;
        }

        return $manifest;
    }

    private function manifestSha(string $releaseId): ?string
    {
        $file = $this->assemblyDir . '/releases/' . $releaseId . '/assembly-manifest.json';
        $sha = is_file($file) ? hash_file('sha256', $file) : false;

        return is_string($sha) ? $sha : null;
    }

    /** @return array<string, array{manifest_sha256: string, content_sha256: string}> */
    private function pluginMembers(string $pluginRoot): array
    {
        $members = [];
        foreach (glob($pluginRoot . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $app = basename($dir);
            if ($app === 'sandadmin' || preg_match('/^sand-[a-z0-9-]+$/', $app) !== 1) {
                continue;
            }
            $manifestFile = $dir . '/manifest.json';
            $manifestSha = is_file($manifestFile) ? hash_file('sha256', $manifestFile) : false;
            if (!is_string($manifestSha)) {
                continue;
            }
            $members[$app] = [
                'manifest_sha256' => $manifestSha,
                'content_sha256' => self::treeContentHash($dir),
            ];
        }

        return $members;
    }

    public static function treeContentHash(string $root): string
    {
        $entries = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                continue;
            }
            $path = $file->getPathname();
            $rel = substr($path, strlen($root) + 1);
            if (str_contains($rel, 'vendor/') || str_contains($rel, 'node_modules/') || str_contains($rel, 'runtime/')) {
                continue;
            }
            $sha = hash_file('sha256', $path);
            if (is_string($sha)) {
                $entries[str_replace('\\', '/', $rel)] = $sha;
            }
        }
        ksort($entries);
        $encoded = json_encode($entries, JSON_UNESCAPED_SLASHES);

        return hash('sha256', is_string($encoded) ? $encoded : '');
    }

    private function safeRelativePath(string $rel): string
    {
        $clean = str_replace('\\', '/', $rel);
        if ($clean === '' || str_starts_with($clean, '/') || str_contains($clean, '..')) {
            throw new \RuntimeException('invalid assembly artifact path: ' . $rel);
        }

        return $clean;
    }

    private function writePointer(string $releaseId): void
    {
        if (!is_dir($this->assemblyDir) && !mkdir($this->assemblyDir, 0750, true) && !is_dir($this->assemblyDir)) {
            throw new \RuntimeException('cannot create assembly root directory: ' . $this->assemblyDir);
        }
        $tmp = $this->assemblyDir . '/.active-release.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $releaseId, LOCK_EX) === false || !rename($tmp, $this->assemblyDir . '/active-release')) {
            @unlink($tmp);
            throw new \RuntimeException('cannot atomically switch assembly activation pointer');
        }
    }

    /** @return resource */
    private function acquirePublisherLock()
    {
        if (!is_dir($this->assemblyDir) && !mkdir($this->assemblyDir, 0750, true) && !is_dir($this->assemblyDir)) {
            throw new \RuntimeException('cannot create assembly root directory: ' . $this->assemblyDir);
        }
        $lock = fopen($this->assemblyDir . '/publisher.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new \RuntimeException('cannot acquire assembly single-publisher lock');
        }

        return $lock;
    }

    /** @param resource $lock */
    private function releasePublisherLock($lock): void
    {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if ($item instanceof \SplFileInfo && $item->isDir()) {
                @rmdir($item->getPathname());
            } elseif ($item instanceof \SplFileInfo) {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
