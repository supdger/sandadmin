<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin\Ecosystem;

use Sandadmin\Contract\KernelApi\KernelApiVersion;

/**
 * sand-plugin.json 强 Schema 校验器。它只认显式声明的最小权限面：
 * 未知字段、宽权限、越根路径、路径穿越、不可解析版本约束一律拒绝；
 * 校验过程不读插件目录、不执行插件代码、不产生文件副作用。
 */
final class SandPluginManifestValidator
{
    private const MAX_BYTES = 65536;

    private const TOP_LEVEL_KEYS = [
        'schema_version',
        'app',
        'version',
        'license',
        'permissions',
        'requires',
        'compatibility',
        'hooks',
    ];

    private const COMPATIBILITY_KEYS = ['kernel', 'php', 'extensions', 'databases'];
    private const PERMISSION_KEYS = ['scopes', 'paths'];
    private const PATH_KINDS = ['read', 'write'];
    private const HOOK_KEYS = ['install', 'enable', 'disable', 'upgrade', 'uninstall'];
    private const READ_ROOTS = ['server', 'web', 'config', 'database', 'migrations', 'resource', 'public'];
    private const WRITE_ROOTS = ['runtime'];
    private const BANNED_PATH_SEGMENTS = ['vendor', 'node_modules'];

    /** MIT 兼容按宽松许可证白名单执法，copyleft 与专有许可不放行。 */
    private const MIT_COMPATIBLE_LICENSES = [
        '0BSD',
        'Apache-2.0',
        'BSD-1-Clause',
        'BSD-2-Clause',
        'BSD-3-Clause',
        'BSD-3-Clause-Clear',
        'CC0-1.0',
        'ISC',
        'MIT',
        'MIT-0',
        'Unlicense',
        'Zlib',
    ];

    /**
     * 逐字段校验并攒问题清单，不抛异常；有问题时 manifest 为 null。
     *
     * @return array{manifest: ?SandPluginManifest, problems: list<string>}
     */
    public static function parse(string $json): array
    {
        if (strlen($json) > self::MAX_BYTES) {
            return ['manifest' => null, 'problems' => ['sand-plugin.json 超过 64KiB 大小上限']];
        }
        $data = json_decode($json, true);
        if (!is_array($data) || array_is_list($data)) {
            return ['manifest' => null, 'problems' => ['sand-plugin.json 不是合法的 JSON 对象']];
        }
        // PHP 的关联数组分不清 JSON {} 与 []；requires/hooks 是对象类型，
        // 单独按对象解码复核，避免把空数组当成合法空对象。
        $decodedDocument = json_decode($json);
        $requiresRaw = new \stdClass();
        $hooksRaw = new \stdClass();
        if ($decodedDocument instanceof \stdClass) {
            if (property_exists($decodedDocument, 'requires')) {
                $requiresRaw = $decodedDocument->requires;
            }
            if (property_exists($decodedDocument, 'hooks')) {
                $hooksRaw = $decodedDocument->hooks;
            }
        }
        /** @var list<string> $problems */
        $problems = [];
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::TOP_LEVEL_KEYS, true)) {
                $problems[] = 'sand-plugin.json 含未知字段：' . (is_string($key) ? $key : gettype($key));
            }
        }

        $schemaVersion = $data['schema_version'] ?? null;
        if ($schemaVersion !== 1) {
            $problems[] = 'sand-plugin.schema_version 必须是数字 1';
        }

        $app = $data['app'] ?? null;
        if (!is_string($app) || !self::validApp($app)) {
            $problems[] = 'sand-plugin.app 缺失或不是 sand- 开头的连字符小写标识';
            $app = '';
        }

        $version = $data['version'] ?? null;
        if (!is_string($version) || !KernelApiVersion::isSemver($version)) {
            $problems[] = 'sand-plugin.version 缺失或不是严格语义化版本';
            $version = '0.0.0';
        }

        $license = $data['license'] ?? null;
        if (!is_string($license) || trim($license) === '') {
            $problems[] = 'sand-plugin.license 缺失或不是字符串';
            $license = '';
        } elseif (!self::licenseCompatible($license)) {
            $problems[] = 'sand-plugin.license 必须是 MIT 兼容许可证或 SPDX 表达式';
        }

        $permission = self::permissionValues($data['permissions'] ?? null, $app, $problems);
        $requires = self::requireValues($requiresRaw, $app, $problems);
        $compatibility = self::compatibilityValues($data['compatibility'] ?? null, $problems);
        $hooks = self::hookValues($hooksRaw, $problems);

        if ($problems !== []) {
            return ['manifest' => null, 'problems' => $problems];
        }

        return [
            'manifest' => new SandPluginManifest(
                1,
                $app,
                $version,
                $license,
                $permission['scopes'],
                $permission['read_paths'],
                $permission['write_paths'],
                $requires,
                $compatibility['kernel'],
                $compatibility['php'],
                $compatibility['extensions'],
                $compatibility['databases'],
                $hooks,
            ),
            'problems' => [],
        ];
    }

    /** 标识规则：sand- 前缀 + 连字符小写；生态内唯一性由依赖解析器按集合复核。 */
    public static function validApp(string $app): bool
    {
        return preg_match('/^sand-[a-z0-9]+(?:-[a-z0-9]+)*$/', $app) === 1;
    }

    /**
     * @param list<string> $problems
     *
     * @return array{scopes: list<string>, read_paths: list<string>, write_paths: list<string>}
     */
    private static function permissionValues(mixed $raw, string $app, array &$problems): array
    {
        $empty = ['scopes' => [], 'read_paths' => [], 'write_paths' => []];
        if (!is_array($raw) || array_is_list($raw)) {
            $problems[] = 'sand-plugin.permissions 缺失或不是对象';

            return $empty;
        }
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, self::PERMISSION_KEYS, true)) {
                $problems[] = 'sand-plugin.permissions 含未知字段：' . (is_string($key) ? $key : gettype($key));
            }
        }

        $domain = str_replace('-', '_', $app);
        $scopes = [];
        $rawScopes = $raw['scopes'] ?? null;
        if (!is_array($rawScopes) || !array_is_list($rawScopes)) {
            $problems[] = 'sand-plugin.permissions.scopes 缺失或不是列表';
        } else {
            foreach ($rawScopes as $scope) {
                if (!is_string($scope) || preg_match('/^[a-z][a-z0-9_]*:[a-z][a-z0-9_]*:[a-z][a-z0-9_]*$/', $scope) !== 1) {
                    $problems[] = 'sand-plugin.permissions.scopes 含非法权限码或宽权限';
                    continue;
                }
                if (!str_starts_with($scope, $domain . ':')) {
                    $problems[] = 'sand-plugin.permissions.scopes 只能声明本插件域 ' . $domain . ' 的权限';
                    continue;
                }
                if (in_array($scope, $scopes, true)) {
                    $problems[] = 'sand-plugin.permissions.scopes 含重复权限：' . $scope;
                    continue;
                }
                $scopes[] = $scope;
            }
        }

        $readPaths = [];
        $writePaths = [];
        $rawPaths = $raw['paths'] ?? null;
        if (!is_array($rawPaths) || array_is_list($rawPaths)) {
            $problems[] = 'sand-plugin.permissions.paths 缺失或不是对象';
        } else {
            foreach (array_keys($rawPaths) as $kind) {
                if (!in_array($kind, self::PATH_KINDS, true)) {
                    $problems[] = 'sand-plugin.permissions.paths 含未知路径种类：' . (is_string($kind) ? $kind : gettype($kind));
                }
            }
            $readPaths = self::pathValues($rawPaths['read'] ?? null, 'read', self::READ_ROOTS, $problems);
            $writePaths = self::pathValues($rawPaths['write'] ?? null, 'write', self::WRITE_ROOTS, $problems);
        }

        return ['scopes' => $scopes, 'read_paths' => $readPaths, 'write_paths' => $writePaths];
    }

    /**
     * @param list<string> $allowedRoots
     * @param list<string> $problems
     *
     * @return list<string>
     */
    private static function pathValues(mixed $raw, string $kind, array $allowedRoots, array &$problems): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            $problems[] = 'sand-plugin.permissions.paths.' . $kind . ' 缺失或不是列表';

            return [];
        }
        $paths = [];
        foreach ($raw as $path) {
            if (!is_string($path)) {
                $problems[] = 'sand-plugin.permissions.paths.' . $kind . ' 含非字符串路径';
                continue;
            }
            $normalized = self::normalizePath($path, $kind, $allowedRoots, $problems);
            if ($normalized === null) {
                continue;
            }
            if (in_array($normalized, $paths, true)) {
                $problems[] = 'sand-plugin.permissions.paths.' . $kind . ' 含重复路径：' . $normalized;
                continue;
            }
            $paths[] = $normalized;
        }

        return $paths;
    }

    /**
     * 规范化并校验相对路径边界。返回 null 时已把问题写入 problems；
     * 合法路径不带开头的 ./ 与结尾 /，但一定保留根目录名本身。
     *
     * @param list<string> $allowedRoots
     * @param list<string> $problems
     */
    private static function normalizePath(string $path, string $kind, array $allowedRoots, array &$problems): ?string
    {
        $label = 'sand-plugin.permissions.paths.' . $kind;
        if ($path === '' || strlen($path) > 240 || str_contains($path, "\0")) {
            $problems[] = $label . ' 含空路径、超长路径或 NUL 字节';

            return null;
        }
        if (str_contains($path, '\\') || str_contains($path, '://') || preg_match('/^[A-Za-z]:/', $path) === 1) {
            $problems[] = $label . ' 路径必须使用 POSIX 相对路径：' . $path;

            return null;
        }
        if (str_starts_with($path, '/') || str_contains($path, '*')) {
            $problems[] = $label . ' 拒绝绝对路径或通配路径：' . $path;

            return null;
        }
        $trimmed = trim($path);
        $trimmed = preg_replace('#/+#', '/', $trimmed);
        if (!is_string($trimmed)) {
            $problems[] = $label . ' 路径无法规范化：' . $path;

            return null;
        }
        $trimmed = trim($trimmed, '/');
        if ($trimmed === '' || $trimmed === '.') {
            $problems[] = $label . ' 拒绝包根整目录授权，必须声明最小目录：' . $path;

            return null;
        }
        if (str_starts_with($trimmed, './')) {
            $trimmed = substr($trimmed, 2);
        }
        $segments = explode('/', $trimmed);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                $problems[] = $label . ' 拒绝路径穿越或不稳定路径段：' . $path;

                return null;
            }
            if (in_array(strtolower($segment), self::BANNED_PATH_SEGMENTS, true)) {
                $problems[] = $label . ' 拒绝依赖目录路径：' . $path;

                return null;
            }
        }
        $root = $segments[0];
        if (!in_array($root, $allowedRoots, true)) {
            $problems[] = $label . ' 路径越出允许边界 ' . implode(',', $allowedRoots) . '：' . $path;

            return null;
        }

        return implode('/', $segments);
    }

    /**
     * @param list<string> $problems
     *
     * @return array<string, string>
     */
    private static function requireValues(mixed $raw, string $app, array &$problems): array
    {
        if (!$raw instanceof \stdClass) {
            $problems[] = 'sand-plugin.requires 必须是 {插件标识: 版本约束} 对象';

            return [];
        }
        $requires = [];
        foreach (get_object_vars($raw) as $dependency => $constraint) {
            if (!is_string($dependency) || !self::validApp($dependency)) {
                $problems[] = 'sand-plugin.requires 的插件标识非法';
                continue;
            }
            if ($dependency === $app) {
                $problems[] = 'sand-plugin.requires 不允许插件依赖自身';
                continue;
            }
            if (!is_string($constraint) || !SemverConstraint::isValid($constraint)) {
                $problems[] = 'sand-plugin.requires[' . $dependency . '] 不是可解析的语义化版本约束';
                continue;
            }
            $requires[$dependency] = trim($constraint);
        }

        return $requires;
    }

    /**
     * @param list<string> $problems
     *
     * @return array{kernel: string, php: string, extensions: list<string>, databases: list<string>}
     */
    private static function compatibilityValues(mixed $raw, array &$problems): array
    {
        $empty = ['kernel' => '*', 'php' => '*', 'extensions' => [], 'databases' => []];
        if (!is_array($raw) || array_is_list($raw)) {
            $problems[] = 'sand-plugin.compatibility 缺失或不是对象';

            return $empty;
        }
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, self::COMPATIBILITY_KEYS, true)) {
                $problems[] = 'sand-plugin.compatibility 含未知字段：' . (is_string($key) ? $key : gettype($key));
            }
        }
        $kernel = $raw['kernel'] ?? null;
        if (!is_string($kernel) || !SemverConstraint::isValid($kernel)) {
            $problems[] = 'sand-plugin.compatibility.kernel 缺失或版本约束不可解析';
            $kernel = '*';
        }
        $php = $raw['php'] ?? null;
        if (!is_string($php) || !SemverConstraint::isValid($php)) {
            $problems[] = 'sand-plugin.compatibility.php 缺失或版本约束不可解析';
            $php = '*';
        }
        $extensions = [];
        $rawExtensions = $raw['extensions'] ?? null;
        if (!is_array($rawExtensions) || !array_is_list($rawExtensions)) {
            $problems[] = 'sand-plugin.compatibility.extensions 缺失或不是列表';
        } else {
            foreach ($rawExtensions as $extension) {
                if (!is_string($extension) || preg_match('/^[a-z0-9_]+(?: [a-z0-9_]+)*$/', $extension) !== 1) {
                    $problems[] = 'sand-plugin.compatibility.extensions 含非法扩展名';
                    continue;
                }
                if (in_array($extension, $extensions, true)) {
                    $problems[] = 'sand-plugin.compatibility.extensions 含重复扩展：' . $extension;
                    continue;
                }
                $extensions[] = $extension;
            }
        }
        $databases = [];
        $rawDatabases = $raw['databases'] ?? null;
        if (!is_array($rawDatabases) || !array_is_list($rawDatabases) || $rawDatabases === []) {
            $problems[] = 'sand-plugin.compatibility.databases 缺失或不是非空列表';
        } else {
            foreach ($rawDatabases as $database) {
                if (!is_string($database) || !in_array($database, ['pgsql', 'mysql'], true)) {
                    $problems[] = 'sand-plugin.compatibility.databases 只允许 pgsql/mysql 子集';
                    continue;
                }
                if (!in_array($database, $databases, true)) {
                    $databases[] = $database;
                }
            }
        }

        return [
            'kernel' => trim($kernel),
            'php' => trim($php),
            'extensions' => $extensions,
            'databases' => $databases,
        ];
    }

    /**
     * @param list<string> $problems
     *
     * @return array<string, string>
     */
    private static function hookValues(mixed $raw, array &$problems): array
    {
        if (!$raw instanceof \stdClass) {
            $problems[] = 'sand-plugin.hooks 必须是对象';

            return [];
        }
        $hooks = [];
        foreach (get_object_vars($raw) as $name => $class) {
            if (!is_string($name) || !in_array($name, self::HOOK_KEYS, true)) {
                $problems[] = 'sand-plugin.hooks 含未知生命周期钩子：' . (is_string($name) ? $name : gettype($name));
                continue;
            }
            if (!is_string($class) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)+$/', $class) !== 1) {
                $problems[] = 'sand-plugin.hooks[' . $name . '] 必须是命名空间完整的类名';
                continue;
            }
            $hooks[$name] = $class;
        }

        return $hooks;
    }

    /** SPDX 表达式的受限实现：许可证标识 + AND/OR + 括号，不支持 WITH 异常。 */
    private static function licenseCompatible(string $expression): bool
    {
        $tokens = preg_split(
            '/\s*(\(|\)|\bAND\b|\bOR\b)\s*/i',
            trim($expression),
            -1,
            PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY,
        );
        if ($tokens === false || $tokens === []) {
            return false;
        }
        $depth = 0;
        foreach ($tokens as $token) {
            if ($token === '(') {
                $depth++;
                if ($depth > 8) {
                    return false;
                }
                continue;
            }
            if ($token === ')') {
                $depth--;
                if ($depth < 0) {
                    return false;
                }
                continue;
            }
            if (preg_match('/^(AND|OR)$/i', $token) === 1) {
                continue;
            }
            if (preg_match('/^[A-Za-z0-9.+-]+$/', $token) !== 1) {
                return false;
            }
        }
        if ($depth !== 0) {
            return false;
        }
        $index = 0;
        $result = self::licenseOr($tokens, $index);

        return $result === true && $index === count($tokens);
    }

    /** @param list<string> $tokens */
    private static function licenseOr(array $tokens, int &$index): ?bool
    {
        $left = self::licenseAnd($tokens, $index);
        if ($left === null) {
            return null;
        }
        while ($index < count($tokens) && strtoupper($tokens[$index]) === 'OR') {
            $index++;
            $right = self::licenseAnd($tokens, $index);
            if ($right === null) {
                return null;
            }
            $left = $left || $right;
        }

        return $left;
    }

    /** @param list<string> $tokens */
    private static function licenseAnd(array $tokens, int &$index): ?bool
    {
        $left = self::licensePrimary($tokens, $index);
        if ($left === null) {
            return null;
        }
        while ($index < count($tokens) && strtoupper($tokens[$index]) === 'AND') {
            $index++;
            $right = self::licensePrimary($tokens, $index);
            if ($right === null) {
                return null;
            }
            $left = $left && $right;
        }

        return $left;
    }

    /** @param list<string> $tokens */
    private static function licensePrimary(array $tokens, int &$index): ?bool
    {
        if ($index >= count($tokens)) {
            return null;
        }
        $token = $tokens[$index];
        if ($token === '(') {
            $index++;
            $value = self::licenseOr($tokens, $index);
            if ($index >= count($tokens) || $tokens[$index] !== ')') {
                return null;
            }
            $index++;

            return $value;
        }
        if ($token === ')' || preg_match('/^(AND|OR)$/i', $token) === 1) {
            return null;
        }
        $index++;

        return in_array($token, self::MIT_COMPATIBLE_LICENSES, true);
    }
}
