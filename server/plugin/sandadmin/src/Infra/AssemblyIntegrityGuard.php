<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra;

/**
 * 不可变装配代次启动门禁，必须先于任何配置加载与启动回调执行。
 *
 * 启用后依次验证固定根边界、Ed25519 代次签名、成员摘要、宿主文件摘要与路由登记，
 * 全部通过才返回文件集合快照；任一环节失败都拒启，调用方不得回落旧清单或扫描目录。
 */
final class AssemblyIntegrityGuard
{
    /** @var list<string> */
    private const REQUIRED_FILES = [
        'assembly-manifest.json',
        'routes.json',
        'plugin-routes.json',
        'permissions.json',
        'permission-tree.json',
        'errors.json',
        'mcp-tools.json',
        'connection-budget.json',
        'frontend-manifest.json',
        'PluginHttpInvoker.php',
    ];

    /** @var list<string> */
    private const REQUIRED_JSON_FILES = [
        'routes.json',
        'plugin-routes.json',
        'permissions.json',
        'permission-tree.json',
        'errors.json',
        'mcp-tools.json',
        'connection-budget.json',
        'frontend-manifest.json',
    ];

    /** @var list<string> */
    private const REQUIRED_MANIFEST_STRINGS = [
        'release_id',
        'kernel_version',
        'kernel_api_version',
        'generator_version',
        'build_kind',
    ];

    /** @var list<string> */
    private const REQUIRED_MANIFEST_SHA256 = [
        'host_contract_sha256',
        'plugin_set_sha256',
    ];

    private function __construct()
    {
    }

    /** 装配机制未启用时返回 null。 */
    public static function verify(KernelPaths $paths): ?AssemblySnapshot
    {
        if (!$paths->assemblyEnabled()) {
            return null;
        }

        $active = $paths->activeAssembly();
        if ($active === null) {
            throw KernelLocationException::invalidAssembly($paths->assemblyRoot(), '装配机制已启用但缺少激活指针或激活代次');
        }
        if (BuildKind::compiled($paths)) {
            $requiredRoot = self::normalizePath($paths->hostRoot('assembly'));
            if (self::realDirectory($paths->assemblyRoot()) !== $requiredRoot) {
                throw KernelLocationException::invalidAssembly($active, '生产构建只允许使用随包只读装配根目录');
            }
            try {
                self::assertReadOnlyTree($paths->assemblyRoot());
            } catch (KernelLocationException $error) {
                // 受控升级会先恢复写权限；进程被 SIGKILL 时 shell 的 EXIT 清理没有机会执行。
                // 启动门禁只在做不到时拒启：能与升级互斥锁串行完成去写位，就先恢复只读边界。
                if (!self::restoreReadOnlyTree($paths)) {
                    throw $error;
                }
                try {
                    self::assertReadOnlyTree($paths->assemblyRoot());
                } catch (KernelLocationException) {
                    throw $error;
                }
            }
        }
        if ($paths->pluginDir() !== $paths->hostRoot('plugin')) {
            throw KernelLocationException::invalidAssembly($active, '装配机制启用时插件目录必须是宿主 plugin/');
        }

        $manifest = self::readJson($active . '/assembly-manifest.json');
        if ($manifest === null) {
            throw KernelLocationException::invalidAssembly($active, 'assembly-manifest.json 缺失或 JSON 损坏');
        }
        self::assertSignature($paths, $active, $manifest);
        self::assertManifestShape($paths, $active, $manifest);
        $members = self::readMembers($active, $manifest);
        $configRoots = self::configRoots($paths);
        $recoveryBackups = self::readInterruptedCommitBackups($paths, $active, $manifest);
        $hostFiles = self::verifyHostFiles($paths, $active, $manifest, $configRoots, $recoveryBackups);
        $files = $hostFiles['paths'];

        return new AssemblySnapshot(
            releaseId: basename($active),
            activeRoot: $active,
            files: $files,
            fileContents: $hostFiles['contents'],
            configRoots: $configRoots,
            routeFiles: self::routeFiles($active, $members['plugin-routes.json'] ?? [], $files, $configRoots),
        );
    }

    /** @param array<string, mixed> $manifest */
    private static function assertManifestShape(KernelPaths $paths, string $activeReal, array $manifest): void
    {
        $strings = [];
        foreach (self::REQUIRED_MANIFEST_STRINGS as $key) {
            $strings[$key] = self::requiredManifestString($manifest, $key, $activeReal);
        }
        $digests = [];
        foreach (self::REQUIRED_MANIFEST_SHA256 as $key) {
            $digests[$key] = self::requiredManifestSha256($manifest, $key, $activeReal);
        }
        if (!is_array($manifest['plugin_versions'] ?? null)) {
            throw KernelLocationException::invalidAssembly($activeReal, 'assembly-manifest.json 缺少 plugin_versions');
        }
        self::assertPluginManifestDigests($manifest, $activeReal);
        if ($strings['release_id'] !== basename($activeReal)) {
            throw KernelLocationException::invalidAssembly($activeReal, 'release_id 与激活代次目录不一致');
        }
        if ($strings['kernel_version'] !== $paths->kernelVersion()) {
            throw KernelLocationException::invalidAssembly($activeReal, '装配内核版本与当前内核不一致');
        }
        $expectedBuildKind = BuildKind::compiled($paths) ? 'compiled' : 'development';
        if ($strings['build_kind'] !== $expectedBuildKind) {
            throw KernelLocationException::invalidAssembly($activeReal, '装配构建形态与当前构建不一致');
        }
        $contract = $paths->hostContract();
        $contractHash = is_file($contract) ? hash_file('sha256', $contract) : false;
        if (!is_string($contractHash) || !hash_equals($digests['host_contract_sha256'], $contractHash)) {
            throw KernelLocationException::invalidAssembly($activeReal, '宿主契约摘要与装配清单不一致');
        }
    }

    /** @param array<string, mixed> $manifest */
    private static function assertPluginManifestDigests(array $manifest, string $activeReal): void
    {
        $digests = $manifest['plugin_manifest_sha256'] ?? null;
        if (!is_array($digests)) {
            throw KernelLocationException::invalidAssembly($activeReal, 'assembly-manifest.json 缺少 plugin_manifest_sha256');
        }
        foreach ($digests as $plugin => $digest) {
            if (!is_string($plugin) || $plugin === '' || !is_string($digest) || preg_match('/^[a-f0-9]{64}$/', $digest) !== 1) {
                throw KernelLocationException::invalidAssembly($activeReal, 'assembly-manifest.json plugin_manifest_sha256 登记格式非法');
            }
        }
    }

    /** @param array<string, mixed> $manifest */
    private static function requiredManifestString(array $manifest, string $key, string $activeReal): string
    {
        $value = $manifest[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw KernelLocationException::invalidAssembly($activeReal, 'assembly-manifest.json 缺少字段 ' . $key);
        }

        return $value;
    }

    /** @param array<string, mixed> $manifest */
    private static function requiredManifestSha256(array $manifest, string $key, string $activeReal): string
    {
        $value = $manifest[$key] ?? null;
        if (!is_string($value) || preg_match('/^[a-f0-9]{64}$/', $value) !== 1) {
            throw KernelLocationException::invalidAssembly($activeReal, 'assembly-manifest.json 字段不是合法 SHA-256：' . $key);
        }

        return $value;
    }

    /**
     * 每个成员只读一次：摘要核对与 JSON 解析用同一份字节。
     *
     * @param array<string, mixed> $manifest
     * @return array<string, array<string, mixed>>
     */
    private static function readMembers(string $activeReal, array $manifest): array
    {
        $paths = $manifest['artifact_paths'] ?? null;
        $digests = $manifest['artifact_sha256'] ?? null;
        if (!is_array($paths) || !array_is_list($paths) || $paths === [] || !is_array($digests) || $digests === []) {
            throw KernelLocationException::invalidAssembly($activeReal, '装配产物路径或摘要清单缺失');
        }

        $normalizedPaths = [];
        foreach ($paths as $path) {
            if (!is_string($path) || !self::safeRelativePath($path)) {
                throw KernelLocationException::invalidAssembly($activeReal, '装配产物路径非法或含路径穿越');
            }
            if (isset($normalizedPaths[$path])) {
                throw KernelLocationException::invalidAssembly($activeReal, '装配产物路径重复登记：' . $path);
            }
            $normalizedPaths[$path] = true;
        }

        foreach ($digests as $path => $digest) {
            if (!is_string($path) || !isset($normalizedPaths[$path]) || !is_string($digest) || preg_match('/^[a-f0-9]{64}$/', $digest) !== 1) {
                throw KernelLocationException::invalidAssembly($activeReal, '装配产物摘要清单与路径登记不一致');
            }
        }
        foreach ($normalizedPaths as $path => $_) {
            if (!array_key_exists($path, $digests)) {
                throw KernelLocationException::invalidAssembly($activeReal, '装配产物缺少摘要登记：' . $path);
            }
        }

        $members = [];
        foreach (array_keys($normalizedPaths) as $path) {
            $content = self::readRegistered($activeReal, $path);
            if (!hash_equals((string) $digests[$path], hash('sha256', $content))) {
                throw KernelLocationException::invalidAssembly($activeReal, '装配成员摘要被篡改或不符：' . $path);
            }
            if (in_array($path, self::REQUIRED_JSON_FILES, true)) {
                $members[$path] = self::decodeJson($content)
                    ?? throw KernelLocationException::invalidAssembly($activeReal, '成员 JSON 损坏：' . $path);
            }
        }

        foreach (self::REQUIRED_FILES as $required) {
            if ($required !== 'assembly-manifest.json' && !isset($normalizedPaths[$required])) {
                throw KernelLocationException::invalidAssembly($activeReal, '必需成员未登记进完整性清单：' . $required);
            }
        }

        if (!is_dir($activeReal . '/translations')) {
            throw KernelLocationException::invalidAssembly($activeReal, '缺少必需成员 translations/');
        }

        $actualFiles = self::scanRegularFiles($activeReal);
        foreach ($actualFiles as $actualFile) {
            if ($actualFile !== 'assembly-manifest.json' && !isset($normalizedPaths[$actualFile])) {
                throw KernelLocationException::invalidAssembly($activeReal, '存在未登记进完整性清单的装配文件：' . $actualFile);
            }
        }

        return $members;
    }

    /**
     * 会被 Webman 当作配置加载的目录及其配置前缀。
     *
     * @return array<string, string|null>
     */
    private static function configRoots(KernelPaths $paths): array
    {
        $roots = ['config' => null];
        $names = is_dir($paths->pluginDir()) ? scandir($paths->pluginDir()) : [];
        if (!is_array($names)) {
            throw KernelLocationException::invalidAssembly($paths->pluginDir(), '插件目录不可读');
        }
        foreach ($names as $name) {
            if ($name !== '.' && $name !== '..' && is_dir($paths->pluginDir($name . '/config'))) {
                $roots['plugin/' . $name . '/config'] = 'plugin.' . $name;
            }
        }
        if ($paths->isVendor()) {
            $roots[substr($paths->kernelConfigDir(), strlen($paths->hostRoot()) + 1)] = 'plugin.sandadmin';
        }

        return $roots;
    }

    /**
     * 核对宿主侧可执行文件摘要；配置目录内出现未登记 PHP 或符号链接即拒绝。
     * 摘要核对所用的同一份字节进入快照，后续配置与路由不再从磁盘读取。
     *
     * @param array<string, mixed> $manifest
     * @param array<string, string|null> $configRoots
     * @param array{active: array<string, string>, target: array<string, string>, target_host_digests: array<string, string>}|null $recoveryBackups
     * @return array{paths: array<string, string>, contents: array<string, string>}
     */
    private static function verifyHostFiles(
        KernelPaths $paths,
        string $activeReal,
        array $manifest,
        array $configRoots,
        ?array $recoveryBackups = null,
    ): array {
        $digests = $manifest['host_file_sha256'] ?? null;
        if (!is_array($digests) || $digests === []) {
            throw KernelLocationException::invalidAssembly($activeReal, 'assembly-manifest.json 缺少 host_file_sha256');
        }
        $hostRoot = $paths->hostRoot();
        $files = [];
        $contents = [];
        foreach ($digests as $path => $digest) {
            if (!is_string($path) || !is_string($digest) || preg_match('/^[a-f0-9]{64}$/', $digest) !== 1) {
                throw KernelLocationException::invalidAssembly($activeReal, 'host_file_sha256 登记格式非法');
            }
            $content = self::readRegistered($hostRoot, $path);
            if (!hash_equals($digest, hash('sha256', $content))) {
                $recovered = self::recoverInterruptedRuntimeFile($path, $digest, $content, $recoveryBackups);
                if ($recovered === null) {
                    throw KernelLocationException::invalidAssembly($activeReal, '宿主文件摘要被篡改或不符：' . $path);
                }
                $content = $recovered;
            }
            $files[$path] = $hostRoot . '/' . $path;
            $contents[$hostRoot . '/' . $path] = $content;
        }
        ksort($files, SORT_STRING);

        foreach (array_keys($configRoots) as $configRoot) {
            $directory = $hostRoot . '/' . $configRoot;
            if (self::realDirectory($directory) !== $directory) {
                throw KernelLocationException::invalidAssembly($directory, '配置目录禁止符号链接');
            }
            $found = [];
            self::scanFilesInto($hostRoot, $configRoot, $found, self::normalizePath($paths->assemblyRoot()));
            foreach ($found as $path) {
                if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'php' && !isset($files[$path])) {
                    if ($recoveryBackups !== null) {
                        $targetDigest = $recoveryBackups['target_host_digests'][$path] ?? null;
                        if (is_string($targetDigest)) {
                            $diskContent = self::readRegistered($hostRoot, $path);
                            if (hash_equals($targetDigest, hash('sha256', $diskContent))) {
                                continue;
                            }
                        }
                    }
                    throw KernelLocationException::invalidAssembly($activeReal, '存在未登记的配置或路由入口：' . $path);
                }
            }
        }

        return ['paths' => $files, 'contents' => $contents];
    }

    /**
     * 若上次受控升级在“写现役运行期产物后、切 current.json 前”被强杀，
     * 验签目标代次并读取双方的 runtime-backup.json，使只读重启仍能加载完整且验签通过的现役代次。
     *
     * @param array<string, mixed> $activeManifest
     * @return array{active: array<string, string>, target: array<string, string>, target_host_digests: array<string, string>}|null
     */
    private static function readInterruptedCommitBackups(KernelPaths $paths, string $activeReal, array $activeManifest): ?array
    {
        $pendingFile = self::normalizePath($paths->assemblyRoot()) . '/.publish/pending-commit.json';
        if (!is_file($pendingFile) || is_link($pendingFile)) {
            return null;
        }
        $pending = self::readJson($pendingFile);
        if ($pending === null) {
            return null;
        }
        $previousId = $pending['previous_release_id'] ?? null;
        $targetId = $pending['target_release_id'] ?? null;
        $targetHash = $pending['target_manifest_sha256'] ?? null;
        if ($previousId !== basename($activeReal)
            || !is_string($targetId) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{2,63}$/', $targetId) !== 1
            || !is_string($targetHash) || preg_match('/^[a-f0-9]{64}$/', $targetHash) !== 1) {
            return null;
        }

        $targetDir = self::normalizePath($paths->assemblyRoot()) . '/releases/' . $targetId;
        $targetReal = realpath($targetDir);
        if (!is_string($targetReal) || !is_dir($targetReal)) {
            return null;
        }
        $targetReal = self::normalizePath($targetReal);
        $targetManifestPath = $targetReal . '/assembly-manifest.json';
        if (!is_file($targetManifestPath) || is_link($targetManifestPath)) {
            return null;
        }
        $observedTargetHash = hash_file('sha256', $targetManifestPath);
        if (!is_string($observedTargetHash) || !hash_equals($targetHash, $observedTargetHash)) {
            return null;
        }
        $targetManifest = self::readJson($targetManifestPath);
        if ($targetManifest === null) {
            return null;
        }
        try {
            self::assertSignature($paths, $targetReal, $targetManifest);
            self::assertManifestShape($paths, $targetReal, $targetManifest);
            self::readMembers($targetReal, $targetManifest);
        } catch (\Throwable) {
            return null;
        }

        $activeBackup = self::readBackupServerFiles($activeReal);
        $targetBackup = self::readBackupServerFiles($targetReal);
        if ($activeBackup === null || $targetBackup === null) {
            return null;
        }
        $targetHostDigests = [];
        $rawTargetDigests = $targetManifest['host_file_sha256'] ?? [];
        if (is_array($rawTargetDigests)) {
            foreach ($rawTargetDigests as $path => $digest) {
                if (is_string($path) && is_string($digest) && preg_match('/^[a-f0-9]{64}$/', $digest) === 1) {
                    $targetHostDigests[$path] = $digest;
                }
            }
        }

        return [
            'active' => $activeBackup,
            'target' => $targetBackup,
            'target_host_digests' => $targetHostDigests,
        ];
    }

    /**
     * @return array<string, string>|null server 相对路径 => 字节
     */
    private static function readBackupServerFiles(string $releaseReal): ?array
    {
        $doc = self::readJson($releaseReal . '/runtime-backup.json');
        if ($doc === null || ($doc['format_version'] ?? null) !== 1 || !is_array($doc['files'] ?? null)) {
            return null;
        }
        $files = [];
        foreach ($doc['files'] as $repoRelative => $entry) {
            if (!is_string($repoRelative) || !str_starts_with($repoRelative, 'server/') || !is_array($entry)) {
                continue;
            }
            $encoded = $entry['content_base64'] ?? null;
            $digest = $entry['sha256'] ?? null;
            if (!is_string($encoded) || !is_string($digest)) {
                return null;
            }
            $bytes = base64_decode($encoded, true);
            if (!is_string($bytes) || !hash_equals($digest, hash('sha256', $bytes))) {
                return null;
            }
            $files[substr($repoRelative, strlen('server/'))] = $bytes;
        }

        return $files;
    }

    /**
     * 仅当磁盘内容与已验签中断目标代次完全一致，且已验签现役快照与期望摘要一致时，
     * 才从现役不可变快照加载该运行期文件；任何第三方篡改一律拒绝。
     *
     * @param array{active: array<string, string>, target: array<string, string>, target_host_digests: array<string, string>}|null $recoveryBackups
     */
    private static function recoverInterruptedRuntimeFile(
        string $path,
        string $expectedDigest,
        string $diskContent,
        ?array $recoveryBackups,
    ): ?string {
        if ($recoveryBackups === null) {
            return null;
        }
        $activeBytes = $recoveryBackups['active'][$path] ?? null;
        $targetBytes = $recoveryBackups['target'][$path] ?? null;
        if (!is_string($activeBytes) || !is_string($targetBytes)) {
            return null;
        }
        if (!hash_equals($expectedDigest, hash('sha256', $activeBytes))) {
            return null;
        }
        if (!hash_equals(hash('sha256', $targetBytes), hash('sha256', $diskContent))) {
            return null;
        }

        return $activeBytes;
    }

    /**
     * @param array<string, mixed> $manifest
     * @param array<string, string> $files
     * @param array<string, string|null> $configRoots
     * @return list<string>
     */
    private static function routeFiles(string $activeReal, array $manifest, array $files, array $configRoots): array
    {
        $routes = $manifest['routes'] ?? null;
        if (!is_array($routes) || !array_is_list($routes) || $routes === []) {
            throw KernelLocationException::invalidAssembly($activeReal, 'plugin-routes.json 缺少有效 routes 路由登记');
        }

        $result = isset($files['config/route.php']) ? ['config/route.php' => $files['config/route.php']] : [];
        foreach ($routes as $entry) {
            if (!is_string($entry) || !self::safeRelativePath($entry) || basename($entry) !== 'route.php') {
                throw KernelLocationException::invalidAssembly($activeReal, '路由登记含非法路径或路径穿越');
            }
            if (isset($result[$entry])) {
                throw KernelLocationException::invalidAssembly($activeReal, '路由登记重复：' . $entry);
            }
            if (!isset($files[$entry])) {
                throw KernelLocationException::invalidAssembly($activeReal, '路由文件缺少摘要登记：' . $entry);
            }
            $result[$entry] = $files[$entry];
        }
        foreach (array_keys($files) as $path) {
            foreach (array_keys($configRoots) as $configRoot) {
                if (basename($path) === 'route.php' && str_starts_with($path, $configRoot . '/') && !isset($result[$path])) {
                    throw KernelLocationException::invalidAssembly($activeReal, '路由入口未登记进 plugin-routes.json：' . $path);
                }
            }
        }

        return array_values($result);
    }

    /** @param array<string, mixed> $manifest */
    private static function assertSignature(KernelPaths $paths, string $activeReal, array $manifest): void
    {
        $signature = $manifest['signature'] ?? null;
        if (!is_array($signature)) {
            throw KernelLocationException::invalidAssembly($activeReal, '装配清单缺少代次签名');
        }
        $kid = $signature['kid'] ?? null;
        $sig = $signature['sig'] ?? null;
        if (($signature['alg'] ?? null) !== 'Ed25519' || !is_string($kid) || !is_string($sig)) {
            throw KernelLocationException::invalidAssembly($activeReal, '装配代次签名格式非法');
        }
        $rawSignature = base64_decode($sig, true);
        if (!is_string($rawSignature) || strlen($rawSignature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw KernelLocationException::invalidAssembly($activeReal, '装配代次签名值非法');
        }

        $publicKey = self::trustedPublicKey($paths->kernelConfigDir('package-trust-root.json'), $kid);
        if ($publicKey === null) {
            throw KernelLocationException::invalidAssembly($activeReal, '装配签名 key 不在受信根内或信任根不可用');
        }

        $payload = $manifest;
        unset($payload['signature']);
        $canonical = self::canonicalJson($payload);
        if (!sodium_crypto_sign_verify_detached($rawSignature, $canonical, $publicKey)) {
            throw KernelLocationException::invalidAssembly($activeReal, '装配代次签名校验失败');
        }
    }

    /** @return non-empty-string|null */
    private static function trustedPublicKey(string $trustFile, string $kid): ?string
    {
        $trust = self::readJson($trustFile);
        if ($trust === null || !is_array($trust['keys'] ?? null)) {
            return null;
        }
        $revoked = $trust['revoked_kids'] ?? [];
        if (is_array($revoked) && in_array($kid, $revoked, true)) {
            return null;
        }
        foreach ($trust['keys'] as $key) {
            if (!is_array($key) || ($key['kid'] ?? null) !== $kid || ($key['alg'] ?? null) !== 'Ed25519') {
                continue;
            }
            $encoded = $key['public_key'] ?? null;
            if (!is_string($encoded)) {
                return null;
            }
            $decoded = base64_decode($encoded, true);
            if (is_string($decoded) && $decoded !== '' && strlen($decoded) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function canonicalJson(array $payload): string
    {
        $sorted = self::sortRecursive($payload);
        $json = json_encode($sorted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            throw KernelLocationException::invalidAssembly('assembly-manifest.json', '装配清单无法规范化签名');
        }

        return $json;
    }

    /**
     * @param array<mixed, mixed> $value
     * @return array<mixed, mixed>
     */
    private static function sortRecursive(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::sortRecursive($item);
            }
        }

        return $value;
    }

    /** @return list<string> */
    private static function scanRegularFiles(string $root): array
    {
        $result = [];
        self::scanFilesInto($root, '', $result);
        sort($result, SORT_STRING);

        return $result;
    }

    /** @param list<string> $result */
    private static function scanFilesInto(string $root, string $relativeDir, array &$result, ?string $skipDir = null): void
    {
        $dir = $relativeDir === '' ? $root : $root . '/' . $relativeDir;
        if ($dir === $skipDir) {
            return;
        }
        $entries = scandir($dir);
        if (!is_array($entries)) {
            throw KernelLocationException::invalidAssembly($root, '装配目录不可读');
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $relative = $relativeDir === '' ? $entry : $relativeDir . '/' . $entry;
            $path = $root . '/' . $relative;
            if (is_link($path)) {
                throw KernelLocationException::invalidAssembly($root, '装配目录内禁止符号链接：' . $relative);
            }
            if (is_dir($path)) {
                self::scanFilesInto($root, $relative, $result, $skipDir);
                continue;
            }
            if (is_file($path)) {
                $result[] = $relative;
            }
        }
    }

    /** 路径任何一段是符号链接、越界或文件缺失都拒绝。 */
    private static function readRegistered(string $root, string $relative): string
    {
        if (!self::safeRelativePath($relative)) {
            throw KernelLocationException::invalidAssembly($root, '路径非法或含路径穿越：' . $relative);
        }
        $file = $root . '/' . $relative;
        $resolved = realpath($file);
        if (!is_string($resolved) || self::normalizePath($resolved) !== $file || !is_file($file) || !is_readable($file)) {
            throw KernelLocationException::invalidAssembly($root, '登记文件缺失、不可读或经符号链接：' . $relative);
        }
        $content = file_get_contents($file);
        if (!is_string($content)) {
            throw KernelLocationException::invalidAssembly($root, '登记文件读取失败：' . $relative);
        }

        return $content;
    }

    private static function safeRelativePath(string $path): bool
    {
        if ($path === '' || str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('/^[A-Za-z]:[\/\\\\]/', $path) === 1) {
            return false;
        }
        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    private static function realDirectory(string $path): string
    {
        $real = realpath($path);
        if (!is_string($real) || !is_dir($real)) {
            throw KernelLocationException::invalidAssembly($path, '目录不存在或不可读');
        }

        return self::normalizePath($real);
    }

    /**
     * 升级强杀后的启动自恢复：只有拿到与 tools/upgrade-assembly.sh 相同的互斥锁，
     * 才把写位重新摘掉。拿不到锁说明升级可能仍在写，启动必须继续 fail-closed。
     */
    private static function restoreReadOnlyTree(KernelPaths $paths): bool
    {
        $runtimeDir = $paths->hostRoot('runtime');
        if (!is_dir($runtimeDir) || is_link($runtimeDir)) {
            return false;
        }
        $handle = @fopen($runtimeDir . '/assembly-upgrade.lock', 'c');
        if ($handle === false) {
            return false;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return false;
        }
        try {
            return self::removeWriteBits($paths->assemblyRoot());
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private static function removeWriteBits(string $path): bool
    {
        if (is_link($path)) {
            return true;
        }
        $permissions = fileperms($path);
        if (!is_int($permissions)) {
            return false;
        }
        if (($permissions & 0o222) !== 0 && !@chmod($path, ($permissions & 0o7777) & ~0o222)) {
            return false;
        }
        if (!is_dir($path)) {
            return is_file($path);
        }
        $entries = scandir($path);
        if (!is_array($entries)) {
            return false;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (!self::removeWriteBits($path . '/' . $entry)) {
                return false;
            }
        }

        return true;
    }

    /** 生产装配根连同所有代次成员都必须对运行账户只读。 */
    private static function assertReadOnlyTree(string $root): void
    {
        $realRoot = self::realDirectory($root);
        self::assertReadOnlyNode($realRoot, $realRoot);
        $entries = scandir($realRoot);
        if (!is_array($entries)) {
            throw KernelLocationException::invalidAssembly($realRoot, '装配根目录不可读');
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $realRoot . '/' . $entry;
            if (is_link($path)) {
                throw KernelLocationException::invalidAssembly($realRoot, '装配目录内禁止符号链接：' . $entry);
            }
            if (is_dir($path)) {
                self::assertReadOnlyTree($path);
                continue;
            }
            if (is_file($path)) {
                self::assertReadOnlyNode($path, $realRoot);
            }
        }
    }

    private static function assertReadOnlyNode(string $path, string $root): void
    {
        // 不能问 is_writable()：root 在 0555/0444 上仍会因 CAP_DAC_OVERRIDE 被判可写，
        // 而生产首装文档正是 sudo 执行。不可变口径直接看权限位，任何写位都拒启。
        $permissions = fileperms($path);
        if (!is_int($permissions) || ($permissions & 0o222) !== 0) {
            throw KernelLocationException::invalidAssembly($root, '生产装配根必须整体只读，禁止可写装配文件或目录');
        }
    }

    private static function normalizePath(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }

    /** @return array<string, mixed>|null */
    private static function readJson(string $file): ?array
    {
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }
        $raw = file_get_contents($file);

        return is_string($raw) ? self::decodeJson($raw) : null;
    }

    /** @return array<string, mixed>|null */
    private static function decodeJson(string $raw): ?array
    {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        $result = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
