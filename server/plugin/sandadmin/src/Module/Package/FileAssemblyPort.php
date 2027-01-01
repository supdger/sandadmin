<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Contract\Build\ContractBuild;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Contract\HostGeneration;
use Sandadmin\Infra\AssemblySwitch;

/**
 * 文件持久化不可变 assembly 端口。
 * 候选 release 先完整落盘并逐项校验，激活只原子替换同目录指针文件；
 * 指针与发布锁都在共享文件系统中，进程退出后仍可恢复，不使用进程内存态。
 *
 * 给定 liveRoot 时，代次目录固定在宿主 runtime 下，宿主启动经 HostGeneration 跟随同一指针读取；
 * 契约产物也会逐个写回宿主源码位置供工具使用，那里允许短暂混合，启动不依赖它。重启宿主即生效。
 */
final class FileAssemblyPort implements AssemblyPort
{
    private const SIGNED_HOST_PROBLEM = 'host has signed assembly enabled; package activation here would not be loaded by it';

    public function __construct(
        private readonly string $assemblyDir,
        private readonly ?string $liveRoot = null,
        /** @var (\Closure(string): void)|null 每写回一个宿主文件后的同步钩子（仅用于测试协调发布中途的重启与中断，生产默认 null） */
        private readonly ?\Closure $onLiveWrite = null,
        /** 插件根，须与宿主启动时的 SAND_PLUGIN_DIR 一致；缺省为仓内 server/plugin */
        private readonly ?string $pluginRoot = null,
    ) {
    }

    public static function forWorkDir(string $workDir, ?string $liveRoot = null, ?\Closure $onLiveWrite = null, ?string $pluginRoot = null): self
    {
        // 宿主启动只认固定位置的指针，自定义工作目录不能把代次带到它找不到的地方
        $assemblyDir = $liveRoot === null ? $workDir . '/assembly' : HostGeneration::directory($liveRoot . '/server');

        return new self($assemblyDir, $liveRoot, $onLiveWrite, $pluginRoot);
    }

    public function sealCurrent(string $repoRoot): void
    {
        if ($this->isSignedHost()) {
            throw new LifecycleException(ErrorCodeRegistry::ASSEMBLY_MISMATCH, 'assembly', [self::SIGNED_HOST_PROBLEM]);
        }
        if ($this->liveRoot === null || HostGeneration::resolve($this->liveRoot . '/server', $this->pluginRoot) !== null) {
            return;
        }
        $lock = $this->acquirePublisherLock();
        try {
            $candidate = $this->buildCandidate($repoRoot);
            // 现有契约本身就构建不出来时宿主原本也启动不了，留给后续发布步骤报出原因
            if ($candidate->succeeded && $candidate->releaseId !== null) {
                $this->writePointer(HostGeneration::BASELINE_POINTER, $candidate->releaseId);
            }
        } finally {
            $this->releasePublisherLock($lock);
        }
    }

    /** 启用签名装配的宿主只认随包签名代次，这里发布的产物它不会读，不能报成功。 */
    private function isSignedHost(): bool
    {
        return $this->liveRoot !== null
            && AssemblySwitch::read($this->liveRoot . '/server', $this->liveRoot . '/server/plugin/sandadmin')->enabled === true;
    }

    public function currentReleaseId(): ?string
    {
        $file = $this->assemblyDir . '/' . HostGeneration::ACTIVE_POINTER;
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
        if ($this->isSignedHost()) {
            return new AssemblyReceipt(false, null, $this->currentReleaseId(), null, false, [self::SIGNED_HOST_PROBLEM], ErrorCodeRegistry::ASSEMBLY_MISMATCH);
        }
        $render = ContractBuild::build($repoRoot, write: false, pluginRoot: $this->pluginRoot($repoRoot), compareExisting: false);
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

        $plugins = $this->pluginMembers($this->pluginRoot($repoRoot));
        $artifactHashes = [];
        foreach ($contents as $rel => $content) {
            $artifactHashes[$rel] = hash('sha256', $content);
        }
        ksort($artifactHashes);
        ksort($plugins);
        $manifestDraft = [
            'schema' => 1,
            'source_hash' => $render['source_hash'],
            'generator_hash' => HostGeneration::generatorHash($repoRoot . '/server'),
            'artifacts' => $artifactHashes,
            'plugins' => $plugins,
            'plugin_root' => ContractBuild::artifactKey($repoRoot, $this->pluginRoot($repoRoot)),
        ];
        $releaseId = HostGeneration::releaseIdOf($manifestDraft);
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
            try {
                if ($this->liveRoot !== null && $current === null) {
                    $this->captureBaseline($releaseId);
                }
                $this->publishLive($releaseId);
                $this->writePointer(HostGeneration::ACTIVE_POINTER, $releaseId);
            } catch (\Throwable $error) {
                $this->publishLive($current);
                throw $error;
            }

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
            if ($current !== $previousReleaseId) {
                $this->publishLive($previousReleaseId);
                $this->writePointer(HostGeneration::ACTIVE_POINTER, $previousReleaseId ?? '');
            }

            return new AssemblyReceipt(true, $previousReleaseId, $current, $previousReleaseId !== null ? $this->manifestSha($previousReleaseId) : null, true);
        } finally {
            $this->releasePublisherLock($lock);
        }
    }

    public function verifyCurrent(string $repoRoot): array
    {
        $current = $this->currentReleaseId();
        // 宿主升级或契约重建后启动读的是宿主文件，不是旧代次
        if ($current === null
            || ($this->liveRoot !== null && HostGeneration::resolve($this->liveRoot . '/server', $this->pluginRoot)?->releaseId !== $current)) {
            $report = ContractBuild::check($repoRoot, $this->pluginRoot);

            return array_merge($report['problems'], $report['mismatches']);
        }
        $problems = $this->verifyRelease($current);
        if ($problems !== []) {
            return $problems;
        }
        $render = ContractBuild::build($repoRoot, write: false, pluginRoot: $this->pluginRoot($repoRoot), compareExisting: false);
        if ($render['result'] !== 'ok') {
            return array_merge($render['problems'], $render['conflicts']);
        }
        $manifest = $this->readManifest($current);
        $released = is_array($manifest['artifacts'] ?? null) ? $manifest['artifacts'] : [];
        $expected = [];
        foreach ($render['artifact_contents'] ?? [] as $rel => $content) {
            $expected[$rel] = hash('sha256', $content);
            if (($released[$rel] ?? null) !== $expected[$rel]) {
                $problems[] = $rel;
            }
        }

        return array_merge($problems, array_map(strval(...), array_keys(array_diff_key($released, $expected))));
    }

    private function pluginRoot(string $repoRoot): string
    {
        return $this->pluginRoot ?? $repoRoot . '/server/plugin';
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
        if (!mkdir($tmp . '/artifacts', 0755, true) && !is_dir($tmp . '/artifacts')) {
            $problems[] = 'cannot create assembly candidate directory: ' . $tmp;

            return false;
        }
        foreach ($contents as $rel => $content) {
            $target = $tmp . '/artifacts/' . HostGeneration::storagePath($rel);
            $parent = dirname($target);
            if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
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
            $file = $dir . '/artifacts/' . HostGeneration::storagePath($rel);
            $actual = is_file($file) ? hash_file('sha256', $file) : false;
            if (!is_string($actual) || !hash_equals($sha, $actual)) {
                $problems[] = 'assembly artifact integrity failed: ' . $rel;
            }
        }
        if ($problems === []) {
            if (HostGeneration::releaseIdOf($manifest) !== $releaseId) {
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
            // 与安装准入同一口径：能装上的插件都要进清单，否则换代后旧 Worker 认不出它变了
            if (!PluginNamingGuard::validateApp($app)['ok']) {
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
            // 契约插件的路由表是宿主发布时生成的派生产物，由代次的 artifacts 摘要覆盖
            if (in_array(str_replace('\\', '/', $rel), ['config/route.php', 'config/route.generated.php'], true)
                && is_file($root . '/contract/openapi.yaml')) {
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

    /** 把代次产物写进宿主；null 表示回到首次发布前的宿主原状。 */
    private function publishLive(?string $releaseId): void
    {
        if ($this->liveRoot === null) {
            return;
        }
        if ($releaseId === null) {
            $this->restoreBaseline();

            return;
        }
        $manifest = $this->readManifest($releaseId);
        $artifacts = is_array($manifest['artifacts'] ?? null) ? $manifest['artifacts'] : [];
        foreach (array_keys($artifacts) as $rel) {
            $rel = (string) $rel;
            if (!$this->publishable($rel)) {
                continue;
            }
            $content = file_get_contents($this->assemblyDir . '/releases/' . $releaseId . '/artifacts/' . HostGeneration::storagePath($rel));
            if (!is_string($content)) {
                throw new \RuntimeException('cannot read assembly artifact: ' . $rel);
            }
            $this->writeAtomic($this->liveFile($rel), $content);
            $this->onLiveWrite?->__invoke($rel);
        }
    }

    /** 只写宿主里已经存在的部分：已移除插件的目录不重建，未随部署携带的前端目录不创建。 */
    private function publishable(string $rel): bool
    {
        $liveRoot = (string) $this->liveRoot;
        $pluginRoot = ContractBuild::artifactAbsolute($liveRoot, ContractBuild::artifactKey($liveRoot, $this->pluginRoot($liveRoot)));
        $target = $this->liveFile($rel);
        $root = str_starts_with($target, $pluginRoot . '/') ? $pluginRoot : $liveRoot;

        return is_dir($root . '/' . explode('/', substr($target, strlen($root) + 1))[0]);
    }

    private function liveFile(string $rel): string
    {
        HostGeneration::storagePath($rel);

        return ContractBuild::artifactAbsolute((string) $this->liveRoot, $rel);
    }

    private function captureBaseline(string $releaseId): void
    {
        $manifest = $this->readManifest($releaseId);
        $artifacts = is_array($manifest['artifacts'] ?? null) ? $manifest['artifacts'] : [];
        $baseline = [];
        foreach (array_keys($artifacts) as $rel) {
            $rel = (string) $rel;
            $file = $this->liveFile($rel);
            $content = is_file($file) ? file_get_contents($file) : false;
            $baseline[$rel] = is_string($content) ? base64_encode($content) : null;
        }
        $encoded = json_encode($baseline, JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            throw new \RuntimeException('cannot encode assembly baseline');
        }
        $this->writeAtomic($this->assemblyDir . '/baseline.json', $encoded);
    }

    private function restoreBaseline(): void
    {
        $file = $this->assemblyDir . '/baseline.json';
        if (!is_file($file)) {
            return;
        }
        $raw = file_get_contents($file);
        $baseline = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($baseline)) {
            throw new \RuntimeException('assembly baseline is unreadable');
        }
        foreach ($baseline as $rel => $encoded) {
            $rel = (string) $rel;
            $target = $this->liveFile($rel);
            if (is_string($encoded)) {
                if ($this->publishable($rel)) {
                    $this->writeAtomic($target, (string) base64_decode($encoded, true));
                }
            } elseif (is_file($target) && !unlink($target)) {
                throw new \RuntimeException('cannot remove assembly artifact: ' . $rel);
            }
        }
    }

    private function writeAtomic(string $target, string $content): void
    {
        $dir = dirname($target);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('cannot create directory: ' . $dir);
        }
        $tmp = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, $content, LOCK_EX) === false || !rename($tmp, $target)) {
            @unlink($tmp);
            throw new \RuntimeException('cannot publish file: ' . $target);
        }
    }

    private function writePointer(string $pointer, string $releaseId): void
    {
        if (!is_dir($this->assemblyDir) && !mkdir($this->assemblyDir, 0755, true) && !is_dir($this->assemblyDir)) {
            throw new \RuntimeException('cannot create assembly root directory: ' . $this->assemblyDir);
        }
        $tmp = $this->assemblyDir . '/.' . $pointer . '.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $releaseId, LOCK_EX) === false || !rename($tmp, $this->assemblyDir . '/' . $pointer)) {
            @unlink($tmp);
            throw new \RuntimeException('cannot atomically switch assembly activation pointer');
        }
    }

    /** @return resource */
    private function acquirePublisherLock()
    {
        if (!is_dir($this->assemblyDir) && !mkdir($this->assemblyDir, 0755, true) && !is_dir($this->assemblyDir)) {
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
