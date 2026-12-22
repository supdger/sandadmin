<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra;

/**
 * 不可变装配代次启动门禁。
 *
 * 只有显式启用装配机制后才返回激活代次；启用后必须同时通过固定根边界、
 * 成员完整性摘要、路由登记与 Ed25519 代次签名验证。任一环节失败都拒启，
 * 调用方不得回落旧清单、扫描插件目录或按空路由继续启动。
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
        'plugin_manifest_sha256',
    ];

    private function __construct()
    {
    }

    public static function validatedActiveAssembly(KernelPaths $paths): ?string
    {
        if (!$paths->assemblyEnabled()) {
            return null;
        }

        $active = $paths->activeAssembly();
        if ($active === null) {
            throw KernelLocationException::invalidAssembly($paths->assemblyRoot(), '装配机制已启用但缺少激活指针或激活代次');
        }

        self::assertValid($paths, $active);

        return $active;
    }

    public static function assertValid(KernelPaths $paths, string $activeAssembly): void
    {
        $assemblyRootReal = self::realDirectory($paths->assemblyRoot());
        $activeReal = self::realDirectory($activeAssembly);
        if (!self::within($assemblyRootReal, $activeReal)) {
            throw KernelLocationException::invalidAssembly($activeAssembly, '激活代次真实路径越出装配根目录');
        }

        if (BuildKind::compiled($paths)) {
            $requiredRoot = self::normalizePath($paths->hostRoot('config/plugin/sandadmin/assembly'));
            if ($assemblyRootReal !== $requiredRoot) {
                throw KernelLocationException::invalidAssembly($activeAssembly, '生产构建只允许使用随包只读装配根目录');
            }
        }

        foreach (self::REQUIRED_FILES as $file) {
            if (!is_file($activeReal . '/' . $file)) {
                throw KernelLocationException::invalidAssembly($activeAssembly, '缺少必需成员 ' . $file);
            }
        }
        if (!is_dir($activeReal . '/translations')) {
            throw KernelLocationException::invalidAssembly($activeAssembly, '缺少必需成员 translations/');
        }
        foreach (self::REQUIRED_JSON_FILES as $file) {
            if (self::readJson($activeReal . '/' . $file) === null) {
                throw KernelLocationException::invalidAssembly($activeAssembly, '成员 JSON 缺失或损坏：' . $file);
            }
        }

        $manifest = self::readJson($activeReal . '/assembly-manifest.json');
        if ($manifest === null) {
            throw KernelLocationException::invalidAssembly($activeAssembly, 'assembly-manifest.json 缺失或 JSON 损坏');
        }
        self::assertManifestShape($paths, $activeReal, $manifest);
        self::assertArtifacts($activeReal, $manifest);
        self::assertRouteRegistration($paths, $activeReal);
        self::assertSignature($paths, $activeReal, $manifest);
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

    /** @param array<string, mixed> $manifest */
    private static function assertArtifacts(string $activeReal, array $manifest): void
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

        foreach (array_keys($normalizedPaths) as $path) {
            $file = self::resolveInside($activeReal, $path);
            if (!is_file($file) || is_link($file)) {
                throw KernelLocationException::invalidAssembly($activeReal, '装配产物缺失或非法：' . $path);
            }
            $actual = hash_file('sha256', $file);
            if (!is_string($actual) || !hash_equals((string) $digests[$path], $actual)) {
                throw KernelLocationException::invalidAssembly($activeReal, '装配成员摘要被篡改或不符：' . $path);
            }
        }

        foreach (self::REQUIRED_FILES as $required) {
            if ($required !== 'assembly-manifest.json' && !isset($normalizedPaths[$required])) {
                throw KernelLocationException::invalidAssembly($activeReal, '必需成员未登记进完整性清单：' . $required);
            }
        }

        $actualFiles = self::scanRegularFiles($activeReal);
        foreach ($actualFiles as $actualFile) {
            if ($actualFile !== 'assembly-manifest.json' && !isset($normalizedPaths[$actualFile])) {
                throw KernelLocationException::invalidAssembly($activeReal, '存在未登记进完整性清单的装配文件：' . $actualFile);
            }
        }
    }

    private static function assertRouteRegistration(KernelPaths $paths, string $activeReal): void
    {
        $manifest = self::readJson($activeReal . '/plugin-routes.json');
        $routes = is_array($manifest) ? ($manifest['routes'] ?? null) : null;
        if (!is_array($routes) || !array_is_list($routes) || $routes === []) {
            throw KernelLocationException::invalidAssembly($activeReal, 'plugin-routes.json 缺少有效 routes 路由登记');
        }

        $hostReal = self::realDirectory($paths->hostRoot());
        $seen = [];
        foreach ($routes as $entry) {
            if (!is_string($entry) || !self::safeRelativePath($entry) || !str_ends_with($entry, 'route.php')) {
                throw KernelLocationException::invalidAssembly($activeReal, '路由登记含非法路径或路径穿越');
            }
            if (isset($seen[$entry])) {
                throw KernelLocationException::invalidAssembly($activeReal, '路由登记重复：' . $entry);
            }
            $seen[$entry] = true;
            $routeFile = self::resolveInside($hostReal, $entry);
            if (!is_file($routeFile)) {
                throw KernelLocationException::invalidAssembly($activeReal, '登记的路由文件不存在：' . $entry);
            }
        }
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
    private static function scanFilesInto(string $root, string $relativeDir, array &$result): void
    {
        $dir = $relativeDir === '' ? $root : $root . '/' . $relativeDir;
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
                self::scanFilesInto($root, $relative, $result);
                continue;
            }
            if (is_file($path)) {
                $result[] = $relative;
            }
        }
    }

    private static function resolveInside(string $root, string $relative): string
    {
        if (!self::safeRelativePath($relative)) {
            throw KernelLocationException::invalidAssembly($root, '路径非法或含路径穿越：' . $relative);
        }
        $path = $root . '/' . $relative;
        $real = realpath($path);
        if (!is_string($real)) {
            return self::normalizePath($path);
        }
        $resolved = self::normalizePath($real);
        if (!self::within($root, $resolved)) {
            throw KernelLocationException::invalidAssembly($root, '真实路径越界：' . $relative);
        }

        return $resolved;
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

    private static function within(string $root, string $path): bool
    {
        return $path === $root || str_starts_with($path, rtrim($root, '/') . '/');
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
        if (!is_string($raw)) {
            return null;
        }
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
