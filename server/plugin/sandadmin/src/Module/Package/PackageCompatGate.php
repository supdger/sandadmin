<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Contract\KernelApi\KernelApiVersion;

/**
 * N06 兼容闸与命名空间保护器：
 * 1. 宿主保留字与保留前缀拦截（PLUGIN_NAMESPACE_RESERVED）；
 * 2. 统一词干与表前缀计算（sand-<stem> -> sand_<stem>_），拦截前缀包含与已卸载保留数据词干冲突；
 * 3. kernel_api 区间、目标数据库驱动/版本/扩展与插件依赖区间校验。
 */
final class PackageCompatGate
{
    /** @var list<string> 契约第 13 节冻结的保留字清单 */
    private const RESERVED_NAMES = [
        'system', 'host', 'sandadmin', 'sand-admin', 'core', 'kernel',
        'plugin', 'plugins', 'default', 'pgsql', 'mysql', 'public',
        'admin', 'api', 'setup', 'health', 'auth', 'mcp', 'security', 'lifecycle',
    ];

    /** @var list<string> 保留表前缀 */
    private const RESERVED_PREFIXES = [
        'sand_system_', 'sand_host_', 'sand_core_', 'sand_kernel_',
    ];

    /**
     * @param list<string> $installedExtensions 目标库已装扩展列表（PG 用，如 ['vector', 'pg_trgm']）
     */
    public function __construct(
        private readonly string $dbDriver,
        private readonly ?string $dbVersion = null,
        private readonly array $installedExtensions = [],
    ) {
    }

    /** 统一计算插件表前缀：sand-ai -> sand_ai_；foo -> sand_foo_。 */
    public static function tablePrefix(string $app): string
    {
        $normalized = strtolower(str_replace('-', '_', trim($app)));
        if (!str_starts_with($normalized, 'sand_')) {
            $normalized = 'sand_' . $normalized;
        }

        return rtrim($normalized, '_') . '_';
    }

    /** 校验插件标识是否命中宿主保留字或保留前缀。 */
    public static function isReserved(string $app): bool
    {
        $lower = strtolower(trim($app));
        if (in_array($lower, self::RESERVED_NAMES, true)) {
            return true;
        }
        $stem = str_starts_with($lower, 'sand-') ? substr($lower, 5) : $lower;
        if (in_array($stem, self::RESERVED_NAMES, true)) {
            return true;
        }
        $prefix = self::tablePrefix($lower);
        foreach (self::RESERVED_PREFIXES as $reserved) {
            if (str_starts_with($prefix, $reserved) || str_starts_with($reserved, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 执行完整兼容闸检查，返回问题清单与主错误码。
     *
     * @param array<string, mixed> $rawManifest
     * @param list<PluginRecord> $existingRecords
     * @return array{ok: bool, error_code: ?string, problems: list<string>}
     */
    public function check(
        PluginPackageManifest $manifest,
        array $rawManifest,
        array $existingRecords,
        PluginRegistry $registry,
    ): array {
        $app = $manifest->app;
        if (self::isReserved($app)) {
            return [
                'ok' => false,
                'error_code' => ErrorCodeRegistry::PLUGIN_NAMESPACE_RESERVED,
                'problems' => [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_NAMESPACE_RESERVED) . ': ' . $app],
            ];
        }

        $prefix = self::tablePrefix($app);
        $declaredPrefix = is_string($rawManifest['table_prefix'] ?? null) ? $rawManifest['table_prefix'] : null;
        if ($declaredPrefix !== null && $declaredPrefix !== '' && $declaredPrefix !== $prefix) {
            return [
                'ok' => false,
                'error_code' => ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION,
                'problems' => [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION) . ': ' . $declaredPrefix . ' != ' . $prefix],
            ];
        }

        // 账本按命名空间分账：插件只能记自己的账，不得借用宿主或其他插件的命名空间
        $migrations = $rawManifest['migrations'] ?? null;
        $namespace = is_array($migrations) ? ($migrations['namespace'] ?? $app) : $app;
        if ($namespace !== $app) {
            return [
                'ok' => false,
                'error_code' => ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION,
                'problems' => [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION) . ': migrations.namespace != ' . $app],
            ];
        }

        // 跨插件词干与前缀包含冲突检测（含已卸载但保留数据的插件）
        foreach ($existingRecords as $record) {
            if ($record->code === $app) {
                continue;
            }
            $otherPrefix = self::tablePrefix($record->code);
            if ($prefix === $otherPrefix || str_starts_with($prefix, $otherPrefix) || str_starts_with($otherPrefix, $prefix)) {
                return [
                    'ok' => false,
                    'error_code' => ErrorCodeRegistry::PLUGIN_CONTRACT_CONFLICT,
                    'problems' => [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_CONTRACT_CONFLICT) . ': ' . $prefix . ' <-> ' . $otherPrefix],
                ];
            }
        }

        if (!KernelApiVersion::satisfies($manifest->kernelApiMin, $manifest->kernelApiMax)) {
            return [
                'ok' => false,
                'error_code' => ErrorCodeRegistry::PLUGIN_VERSION_INCOMPATIBLE,
                'problems' => [
                    'kernel_api ' . $manifest->kernelApiMin . '~' . $manifest->kernelApiMax
                    . ' != ' . KernelApiVersion::CURRENT,
                ],
            ];
        }

        if (!in_array($this->dbDriver, $manifest->databases, true)) {
            return [
                'ok' => false,
                'error_code' => ErrorCodeRegistry::PLUGIN_DB_INCOMPATIBLE,
                'problems' => [
                    ErrorText::forCode(ErrorCodeRegistry::PLUGIN_DB_INCOMPATIBLE)
                    . ': ' . $this->dbDriver . ' (' . implode(',', $manifest->databases) . ')',
                ],
            ];
        }

        // 结构化 database_requirements 校验（驱动最低版本与 PG 必需扩展）
        $dbReqs = $rawManifest['database_requirements'] ?? null;
        if (is_array($dbReqs) && is_array($dbReqs[$this->dbDriver] ?? null)) {
            $driverReq = $dbReqs[$this->dbDriver];
            $minVersion = is_string($driverReq['min_version'] ?? null) ? $driverReq['min_version'] : null;
            if ($minVersion !== null) {
                $versionKnown = is_string($this->dbVersion)
                    && preg_match('/^\d+(?:\.\d+){0,2}/', $this->dbVersion) === 1;
                if (!$versionKnown || version_compare((string) $this->dbVersion, $minVersion, '<')) {
                    return [
                        'ok' => false,
                        'error_code' => ErrorCodeRegistry::PLUGIN_DB_INCOMPATIBLE,
                        'problems' => [
                            ErrorText::forCode(ErrorCodeRegistry::PLUGIN_DB_INCOMPATIBLE)
                            . ': ' . $this->dbDriver . ' ' . ($versionKnown ? (string) $this->dbVersion : 'unknown')
                            . ' < ' . $minVersion,
                        ],
                    ];
                }
            }
            $extensions = is_array($driverReq['extensions'] ?? null) ? $driverReq['extensions'] : [];
            $requiredExts = is_array($extensions['required'] ?? null) ? $extensions['required'] : [];
            $missingExts = [];
            foreach ($requiredExts as $ext) {
                if (is_string($ext) && !in_array($ext, $this->installedExtensions, true)) {
                    $missingExts[] = $ext;
                }
            }
            if ($missingExts !== []) {
                return [
                    'ok' => false,
                    'error_code' => ErrorCodeRegistry::PLUGIN_DB_EXT_MISSING,
                    'problems' => [
                        ErrorText::forCode(ErrorCodeRegistry::PLUGIN_DB_EXT_MISSING)
                        . ': ' . implode(',', $missingExts),
                    ],
                ];
            }
        }

        $installed = $registry->installedVersions();
        foreach ($manifest->requires as $dep => $range) {
            $ends = explode(',', $range);
            $depMin = trim($ends[0]);
            $depMax = trim($ends[1] ?? '');
            $depVersion = $installed[$dep] ?? null;
            if ($depVersion === null) {
                return [
                    'ok' => false,
                    'error_code' => ErrorCodeRegistry::PLUGIN_DEPENDENCY_MISSING,
                    'problems' => [$dep . ' (' . $range . ')'],
                ];
            }
            if (!KernelApiVersion::isSemver($depVersion)
                || KernelApiVersion::compare($depVersion, $depMin) < 0
                || KernelApiVersion::compare($depVersion, $depMax) > 0) {
                return [
                    'ok' => false,
                    'error_code' => ErrorCodeRegistry::PLUGIN_DEPENDENCY_MISSING,
                    'problems' => [$dep . ' ' . $depVersion . ' !in ' . $range],
                ];
            }
        }

        return ['ok' => true, 'error_code' => null, 'problems' => []];
    }
}
