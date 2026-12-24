<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Contract\KernelApi\KernelApiVersion;

/**
 * 插件安装/升级/启用/停用/卸载的统一兼容性与依赖判定引擎（N06）：
 * - kernel_api 语义化版本区间判定（支持仅声明下限的同主版本向上兼容）；
 * - 数据库驱动、版本下限、必选扩展与可选扩展判定；
 * - 插件前置依赖版本判定与停用/卸载时的反向依赖判定；
 * - 升级降级阻断与跨插件命名/表前缀冲突检测。
 * 全程纯只读、零副作用，返回结构化 error_code、problems 与可选扩展 warnings。
 */
final class PluginCompatibility
{
    /**
     * 检查目标宿主 kernel_api 版本是否满足插件声明。
     *
     * @return array{ok: bool, problems: list<string>, error_code: ?string}
     */
    public static function checkKernelApi(
        PluginPackageManifest $manifest,
        string $hostApiVersion = KernelApiVersion::CURRENT,
    ): array {
        if (!KernelApiVersion::isSemver($hostApiVersion)) {
            return [
                'ok' => false,
                'problems' => [PackageText::message('compat_host_kernel_invalid', ['version' => $hostApiVersion])],
                'error_code' => ErrorCodeRegistry::PLUGIN_VERSION_INCOMPATIBLE,
            ];
        }
        $hostMajor = explode('.', $hostApiVersion)[0];
        $minMajor = explode('.', $manifest->kernelApiMin)[0];
        if ($hostMajor !== $minMajor || KernelApiVersion::compare($hostApiVersion, $manifest->kernelApiMin) < 0) {
            return [
                'ok' => false,
                'problems' => [
                    PackageText::message('compat_kernel_min_failed', [
                        'min' => $manifest->kernelApiMin,
                        'host' => $hostApiVersion,
                    ]),
                ],
                'error_code' => ErrorCodeRegistry::PLUGIN_VERSION_INCOMPATIBLE,
            ];
        }
        if ($manifest->declaredApiMax !== null
            && KernelApiVersion::compare($hostApiVersion, $manifest->declaredApiMax) > 0) {
            return [
                'ok' => false,
                'problems' => [
                    PackageText::message('compat_kernel_max_failed', [
                        'min' => $manifest->kernelApiMin,
                        'max' => $manifest->declaredApiMax,
                        'host' => $hostApiVersion,
                    ]),
                ],
                'error_code' => ErrorCodeRegistry::PLUGIN_VERSION_INCOMPATIBLE,
            ];
        }

        return ['ok' => true, 'problems' => [], 'error_code' => null];
    }

    /**
     * 检查目标数据库驱动、版本下限以及必选/可选扩展。
     * 必选扩展缺失阻断安装（PLUGIN_DB_EXTENSION_MISSING）；
     * 可选扩展缺失不阻断，仅作为 warnings 返回给调用方记录。
     *
     * @param list<string> $installedExtensions 目标数据库当前已启用扩展名列表
     * @return array{ok: bool, problems: list<string>, warnings: list<string>, missing_optional_extensions: list<string>, error_code: ?string}
     */
    public static function checkDatabase(
        PluginPackageManifest $manifest,
        string $driver,
        ?string $serverVersion = null,
        array $installedExtensions = [],
    ): array {
        $normalizedDriver = strtolower(trim($driver));
        if (!in_array($normalizedDriver, $manifest->databases, true)) {
            return [
                'ok' => false,
                'problems' => [
                    PackageText::message('compat_db_driver_unsupported', [
                        'driver' => $driver,
                        'declared' => implode(',', $manifest->databases),
                    ]),
                ],
                'warnings' => [],
                'missing_optional_extensions' => [],
                'error_code' => ErrorCodeRegistry::PLUGIN_DB_INCOMPATIBLE,
            ];
        }

        $requirement = $manifest->requirementFor($normalizedDriver)
            ?? PluginDatabaseRequirement::defaultFor($normalizedDriver);

        if ($serverVersion === null || trim($serverVersion) === '' || preg_match('/^\d+(?:\.\d+){0,2}/', trim($serverVersion)) !== 1) {
            return [
                'ok' => false,
                'problems' => [PackageText::message('compat_db_version_unknown', ['driver' => $normalizedDriver])],
                'warnings' => [],
                'missing_optional_extensions' => [],
                'error_code' => ErrorCodeRegistry::PLUGIN_DB_INCOMPATIBLE,
            ];
        }
        if (PluginDatabaseRequirement::compareVersions($serverVersion, $requirement->minVersion) < 0) {
            return [
                'ok' => false,
                'problems' => [
                    PackageText::message('compat_db_version_too_old', [
                        'driver' => $normalizedDriver,
                        'actual' => $serverVersion,
                        'required' => $requirement->minVersion,
                    ]),
                ],
                'warnings' => [],
                'missing_optional_extensions' => [],
                'error_code' => ErrorCodeRegistry::PLUGIN_DB_INCOMPATIBLE,
            ];
        }

        $available = [];
        foreach ($installedExtensions as $ext) {
            $available[strtolower(trim($ext))] = true;
        }

        $missingRequired = [];
        foreach ($requirement->requiredExtensions as $ext) {
            if (!isset($available[strtolower($ext)])) {
                $missingRequired[] = $ext;
            }
        }
        if ($missingRequired !== []) {
            return [
                'ok' => false,
                'problems' => [
                    PackageText::message('compat_db_ext_missing', [
                        'driver' => $normalizedDriver,
                        'extensions' => implode(', ', $missingRequired),
                    ]),
                ],
                'warnings' => [],
                'missing_optional_extensions' => [],
                'error_code' => ErrorCodeRegistry::PLUGIN_DB_EXT_MISSING,
            ];
        }

        $missingOptional = [];
        $warnings = [];
        foreach ($requirement->optionalExtensions as $ext) {
            if (!isset($available[strtolower($ext)])) {
                $missingOptional[] = $ext;
                $warnings[] = PackageText::message('compat_db_opt_ext_missing', ['extension' => $ext]);
            }
        }

        return [
            'ok' => true,
            'problems' => [],
            'warnings' => $warnings,
            'missing_optional_extensions' => $missingOptional,
            'error_code' => null,
        ];
    }

    /**
     * 检查前置插件依赖是否已安装且版本落在声明区间内。
     *
     * @param array<string, string> $installedVersions app => version
     * @return array{ok: bool, problems: list<string>, error_code: ?string}
     */
    public static function checkDependencies(PluginPackageManifest $manifest, array $installedVersions): array
    {
        $problems = [];
        $errorCode = null;
        foreach ($manifest->requires as $dep => $range) {
            $depVersion = $installedVersions[$dep] ?? null;
            if ($depVersion === null) {
                $problems[] = PackageText::message('compat_dep_missing', ['dep' => $dep, 'range' => $range]);
                $errorCode ??= ErrorCodeRegistry::PLUGIN_DEPENDENCY_MISSING;
                continue;
            }
            if (!self::versionSatisfiesRange($depVersion, $range)) {
                $problems[] = PackageText::message('compat_dep_version_mismatch', [
                    'dep' => $dep,
                    'actual' => $depVersion,
                    'range' => $range,
                ]);
                $errorCode ??= ErrorCodeRegistry::PLUGIN_VERSION_INCOMPATIBLE;
            }
        }

        if ($problems !== []) {
            return ['ok' => false, 'problems' => $problems, 'error_code' => $errorCode];
        }

        return ['ok' => true, 'problems' => [], 'error_code' => null];
    }

    /**
     * 反向依赖检查：停用或卸载目标插件前，检查是否有其他已安装/已启用插件依赖它。
     *
     * @param array<string, array<string, string>> $installedRequires 现存插件 app => (depApp => range)
     * @return array{ok: bool, dependents: list<string>, problems: list<string>, error_code: ?string}
     */
    public static function checkReverseDependencies(string $targetApp, array $installedRequires): array
    {
        $dependents = [];
        foreach ($installedRequires as $pluginApp => $requires) {
            if ($pluginApp === $targetApp) {
                continue;
            }
            if (array_key_exists($targetApp, $requires)) {
                $dependents[] = $pluginApp;
            }
        }
        sort($dependents);
        if ($dependents !== []) {
            return [
                'ok' => false,
                'dependents' => $dependents,
                'problems' => [
                    PackageText::message('compat_reverse_dep_blocked', [
                        'target' => $targetApp,
                        'dependents' => implode(', ', $dependents),
                    ]),
                ],
                'error_code' => ErrorCodeRegistry::PLUGIN_DEPENDENCY_BLOCKED,
            ];
        }

        return ['ok' => true, 'dependents' => [], 'problems' => [], 'error_code' => null];
    }

    /**
     * 检查升级版本变更：同版本拒绝，降级明确返回 PLUGIN_DOWNGRADE_FORBIDDEN。
     * 同时核验升级后的新版本不会破坏已有反向依赖插件的版本区间要求。
     *
     * @param array<string, array<string, string>> $installedRequires 现存插件 app => (depApp => range)
     * @return array{ok: bool, problems: list<string>, error_code: ?string}
     */
    public static function checkUpgrade(
        PluginPackageManifest $manifest,
        string $currentVersion,
        array $installedRequires = [],
    ): array {
        if (!KernelApiVersion::isSemver($currentVersion)) {
            return [
                'ok' => false,
                'problems' => [PackageText::message('compat_current_version_invalid', ['version' => $currentVersion])],
                'error_code' => ErrorCodeRegistry::PLUGIN_VERSION_INCOMPATIBLE,
            ];
        }
        $cmp = KernelApiVersion::compare($manifest->version, $currentVersion);
        if ($cmp < 0) {
            return [
                'ok' => false,
                'problems' => [
                    PackageText::message('compat_downgrade_forbidden', [
                        'target' => $manifest->version,
                        'current' => $currentVersion,
                    ]),
                ],
                'error_code' => ErrorCodeRegistry::PLUGIN_DOWNGRADE_FORBIDDEN,
            ];
        }
        if ($cmp === 0) {
            return [
                'ok' => false,
                'problems' => [PackageText::message('compat_same_version', ['version' => $currentVersion])],
                'error_code' => ErrorCodeRegistry::PLUGIN_VERSION_INCOMPATIBLE,
            ];
        }

        $broken = [];
        foreach ($installedRequires as $pluginApp => $requires) {
            if ($pluginApp === $manifest->app || !array_key_exists($manifest->app, $requires)) {
                continue;
            }
            $range = $requires[$manifest->app];
            if (!self::versionSatisfiesRange($manifest->version, $range)) {
                $broken[] = PackageText::message('compat_upgrade_breaks_dependent', [
                    'dependent' => $pluginApp,
                    'target' => $manifest->app,
                    'range' => $range,
                    'version' => $manifest->version,
                ]);
            }
        }
        $graph = $installedRequires;
        $graph[$manifest->app] = $manifest->requires;
        foreach (array_keys($manifest->requires) as $dependency) {
            $path = self::dependencyPathTo($dependency, $manifest->app, $graph, []);
            if ($path !== null) {
                $chain = array_merge([$manifest->app], $path);
                $broken[] = PackageText::message('compat_dependency_cycle', ['chain' => implode(' -> ', $chain)]);
                break;
            }
        }
        if ($broken !== []) {
            return [
                'ok' => false,
                'problems' => $broken,
                'error_code' => ErrorCodeRegistry::PLUGIN_DEPENDENCY_BLOCKED,
            ];
        }

        return ['ok' => true, 'problems' => [], 'error_code' => null];
    }

    /**
     * 在依赖图里寻找从当前插件回到目标插件的路径；只读 DFS，路径用于人读报错。
     *
     * @param array<string, array<string, string>> $graph
     * @param array<string, bool> $trail
     * @return list<string>|null
     */
    private static function dependencyPathTo(string $current, string $target, array $graph, array $trail): ?array
    {
        if (isset($trail[$current])) {
            return null;
        }
        $trail[$current] = true;
        foreach (array_keys($graph[$current] ?? []) as $dependency) {
            if ($dependency === $target) {
                return array_merge(array_keys($trail), [$dependency]);
            }
            $path = self::dependencyPathTo($dependency, $target, $graph, $trail);
            if ($path !== null) {
                return $path;
            }
        }

        return null;
    }

    /**
     * 安装/升级前的一站式兼容与所有权综合判定。
     *
     * @param list<string> $installedExtensions 目标数据库已启用扩展
     * @param array<string, string> $installedVersions 实例内已装插件 app => version
     * @param list<string> $occupiedApps 已安装及已卸载保留数据的全部插件 app 列表
     * @param array<string, array<string, string>> $installedRequires 现存插件依赖表（升级时校验反向兼容）
     * @return array{ok: bool, problems: list<string>, warnings: list<string>, missing_optional_extensions: list<string>, error_code: ?string}
     */
    public static function evaluate(
        PluginPackageManifest $manifest,
        string $driver,
        ?string $serverVersion = null,
        array $installedExtensions = [],
        array $installedVersions = [],
        array $occupiedApps = [],
        ?string $currentVersion = null,
        array $installedRequires = [],
        string $hostApiVersion = KernelApiVersion::CURRENT,
    ): array {
        $problems = [];
        $warnings = [];
        $missingOptional = [];
        $errorCode = null;

        $appCheck = PluginNamingGuard::validateApp($manifest->app);
        if (!$appCheck['ok'] && $appCheck['problem'] !== null) {
            $problems[] = $appCheck['problem'];
            $errorCode = $appCheck['error_code'];
        }

        $conflictCheck = PluginNamingGuard::checkCrossPluginConflicts($manifest->app, $occupiedApps);
        if (!$conflictCheck['ok']) {
            $problems = array_merge($problems, $conflictCheck['problems']);
            $errorCode ??= $conflictCheck['error_code'];
        }

        $kernelCheck = self::checkKernelApi($manifest, $hostApiVersion);
        if (!$kernelCheck['ok']) {
            $problems = array_merge($problems, $kernelCheck['problems']);
            $errorCode ??= $kernelCheck['error_code'];
        }

        $dbCheck = self::checkDatabase($manifest, $driver, $serverVersion, $installedExtensions);
        if (!$dbCheck['ok']) {
            $problems = array_merge($problems, $dbCheck['problems']);
            $errorCode ??= $dbCheck['error_code'];
        } else {
            $warnings = array_merge($warnings, $dbCheck['warnings']);
            $missingOptional = $dbCheck['missing_optional_extensions'];
        }
        $normalizedDriver = strtolower(trim($driver));
        if ($manifest->migrations !== null && !array_key_exists($normalizedDriver, $manifest->migrations->directories)) {
            $problems[] = PackageText::message('migration_driver_dir_missing', ['driver' => $normalizedDriver]);
            $errorCode ??= ErrorCodeRegistry::PLUGIN_DB_INCOMPATIBLE;
        }

        $depCheck = self::checkDependencies($manifest, $installedVersions);
        if (!$depCheck['ok']) {
            $problems = array_merge($problems, $depCheck['problems']);
            $errorCode ??= $depCheck['error_code'];
        }

        if ($currentVersion !== null) {
            $upgradeCheck = self::checkUpgrade($manifest, $currentVersion, $installedRequires);
            if (!$upgradeCheck['ok']) {
                $problems = array_merge($problems, $upgradeCheck['problems']);
                $errorCode ??= $upgradeCheck['error_code'];
            }
        }

        return [
            'ok' => $problems === [],
            'problems' => $problems,
            'warnings' => $warnings,
            'missing_optional_extensions' => $missingOptional,
            'error_code' => $errorCode,
        ];
    }

    /** 校验某个语义化版本是否落在 "min,max" 或单下限 "min"（同主版本向上兼容）区间内。 */
    public static function versionSatisfiesRange(string $version, string $range): bool
    {
        if (!KernelApiVersion::isSemver($version)) {
            return false;
        }
        $ends = explode(',', $range);
        if (count($ends) === 1) {
            $min = trim($ends[0]);
            if (!KernelApiVersion::isSemver($min)) {
                return false;
            }

            return explode('.', $version)[0] === explode('.', $min)[0]
                && KernelApiVersion::compare($version, $min) >= 0;
        }
        if (count($ends) !== 2) {
            return false;
        }
        $min = trim($ends[0]);
        $max = trim($ends[1]);
        if (!KernelApiVersion::isSemver($min) || !KernelApiVersion::isSemver($max)) {
            return false;
        }

        return explode('.', $version)[0] === explode('.', $min)[0]
            && KernelApiVersion::compare($version, $min) >= 0
            && KernelApiVersion::compare($version, $max) <= 0;
    }
}
