<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;

/**
 * 插件命名、保留命名空间与对象前缀守卫（P0-08 / N00 x-plugin-naming-rules）。
 * - 统一由宿主按插件标识计算表前缀（sand-ai -> sand_ai_），禁止插件自报前缀取得删表权；
 * - 强制拦保留字、保留 PHP 命名空间与跨插件前缀碰撞/包含关系（含已卸载保留数据插件）。
 */
final class PluginNamingGuard
{
    /** N00 冻结的保留 app/词干清单。 */
    public const RESERVED_IDENTIFIERS = [
        'system',
        'host',
        'sandadmin',
        'sand-admin',
        'core',
        'kernel',
        'plugin',
        'plugins',
        'default',
        'pgsql',
        'mysql',
        'public',
        'admin',
        'api',
        'setup',
        'health',
        'auth',
        'mcp',
        'security',
        'lifecycle',
    ];

    /** 宿主保留表前缀，业务插件一律禁止占用。 */
    public const RESERVED_TABLE_PREFIXES = [
        'sand_system_',
        'sand_host_',
        'sand_core_',
        'sand_kernel_',
    ];

    /** 宿主与框架保留 PHP 命名空间根段（大小写不敏感比较）。 */
    public const RESERVED_PHP_NAMESPACES = [
        'sandadmin',
        'webman',
        'workerman',
        'support',
        'app',
        'config',
        'doctrine',
        'symfony',
        'illuminate',
        'psr',
    ];

    /** 规范化插件 app 标识为词干（sand-ai -> sand_ai）。 */
    public static function stemForApp(string $app): string
    {
        return str_replace('-', '_', strtolower($app));
    }

    /** 规范化紧凑词干用于 PHP 命名空间（sand-ai -> sandai）。 */
    public static function compactStemForApp(string $app): string
    {
        return str_replace('-', '', strtolower($app));
    }

    /**
     * 宿主统一计算的业务表前缀，必须与 N02 MigrationOwnershipScope::derivePluginTablePrefix
     * 对同一插件名导出完全一致：业务对象统一落在 sand_<stem>_ 下；
     * app 自带 sand- 生态前缀时不重复叠加（sand-ai -> sand_ai_，inventory -> sand_inventory_）。
     */
    public static function expectedTablePrefix(string $app): string
    {
        $stem = self::stemForApp($app);
        $stripped = str_starts_with($stem, 'sand_') ? substr($stem, 5) : $stem;

        return 'sand_' . $stripped . '_';
    }

    /** 对象名是否落在该插件的宿主推导前缀内；空前缀名与宿主保留前缀一律不许。 */
    public static function allowsTableName(string $app, string $tableName): bool
    {
        $lower = strtolower($tableName);
        foreach (self::RESERVED_TABLE_PREFIXES as $reservedPrefix) {
            if (str_starts_with($lower, $reservedPrefix)) {
                return false;
            }
        }
        $prefix = self::expectedTablePrefix($app);

        return str_starts_with($lower, $prefix) && strlen($lower) > strlen($prefix);
    }

    /**
     * 按结构清单登记核对对象归属，语义对齐 N02 MigrationOwnershipScope::ownsRegisteredObject。
     * 空登记不等于放行。
     *
     * @param list<string> $ownedObjects table:/sequence:/index:schema.name 形式的登记键
     */
    public static function ownsRegisteredObject(string $app, string $objectType, string $objectName, array $ownedObjects): bool
    {
        $objectType = strtolower($objectType);
        $objectName = strtolower($objectName);
        foreach ($ownedObjects as $key) {
            $lowerKey = strtolower($key);
            if (!str_starts_with($lowerKey, $objectType . ':')) {
                continue;
            }
            $registeredName = substr($lowerKey, strlen($objectType) + 1);
            $dot = strrpos($registeredName, '.');
            if ($dot !== false) {
                // 登记键带 schema 时只允许插件契约承认的受控 schema（pgsql public、
                // mysql 逻辑库键 mysql）。不能把 other_schema.obj 截尾后当成同名插件对象。
                $schema = substr($registeredName, 0, $dot);
                if (!in_array($schema, ['public', 'mysql'], true)) {
                    continue;
                }
                $registeredName = substr($registeredName, $dot + 1);
            }
            if (hash_equals($registeredName, $objectName)) {
                return true;
            }
        }

        return false;
    }

    /** 期望的 D02 标准 PHP 命名空间前缀（如 sand-ai -> plugin\sandai\src\）。 */
    public static function expectedPhpNamespace(string $app): string
    {
        return 'plugin\\' . self::compactStemForApp($app) . '\\src\\';
    }

    /**
     * 校验插件 app 标识是否合法且未命中系统保留词。
     *
     * @return array{ok: bool, problem: ?string, error_code: ?string}
     */
    public static function validateApp(string $app): array
    {
        if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $app) !== 1) {
            return [
                'ok' => false,
                'problem' => PackageText::message('naming_app_invalid'),
                'error_code' => ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID,
            ];
        }
        $normalized = strtolower($app);
        $stem = self::stemForApp($normalized);
        $stripped = str_starts_with($stem, 'sand_') ? substr($stem, 5) : $stem;
        if (in_array($normalized, self::RESERVED_IDENTIFIERS, true)
            || in_array($stem, self::RESERVED_IDENTIFIERS, true)
            || in_array($stripped, self::RESERVED_IDENTIFIERS, true)) {
            return [
                'ok' => false,
                'problem' => PackageText::message('naming_app_reserved', ['app' => $app]),
                'error_code' => ErrorCodeRegistry::PLUGIN_NAMESPACE_RESERVED,
            ];
        }
        $prefix = self::expectedTablePrefix($normalized);
        foreach (self::RESERVED_TABLE_PREFIXES as $reservedPrefix) {
            if ($prefix === $reservedPrefix || str_starts_with($prefix, $reservedPrefix)) {
                return [
                    'ok' => false,
                    'problem' => PackageText::message('naming_prefix_reserved', ['prefix' => $prefix]),
                    'error_code' => ErrorCodeRegistry::PLUGIN_NAMESPACE_RESERVED,
                ];
            }
        }

        return ['ok' => true, 'problem' => null, 'error_code' => null];
    }

    /**
     * 校验 manifest.table_prefix 是否与宿主统一计算结果一致，严禁自报其他前缀。
     *
     * @return array{ok: bool, problem: ?string, error_code: ?string}
     */
    public static function validateTablePrefix(string $app, string $declaredPrefix): array
    {
        $lower = strtolower($declaredPrefix);
        foreach (self::RESERVED_TABLE_PREFIXES as $reservedPrefix) {
            if ($lower === $reservedPrefix || str_starts_with($lower, $reservedPrefix)) {
                return [
                    'ok' => false,
                    'problem' => PackageText::message('naming_declared_prefix_reserved', ['prefix' => $declaredPrefix]),
                    'error_code' => ErrorCodeRegistry::PLUGIN_NAMESPACE_RESERVED,
                ];
            }
        }
        $expected = self::expectedTablePrefix($app);
        if ($declaredPrefix !== $expected) {
            return [
                'ok' => false,
                'problem' => PackageText::message('naming_declared_prefix_mismatch', [
                    'expected' => $expected,
                    'actual' => $declaredPrefix,
                ]),
                'error_code' => ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION,
            ];
        }

        return ['ok' => true, 'problem' => null, 'error_code' => null];
    }

    /**
     * 校验 PHP 命名空间声明：禁止保留根命名空间，强制要求 plugin\<stem>\... 前缀。
     *
     * @return array{ok: bool, problem: ?string, error_code: ?string}
     */
    public static function validatePhpNamespace(string $namespace, ?string $app = null): array
    {
        $trimmed = trim($namespace, '\\');
        if ($trimmed === '') {
            return [
                'ok' => false,
                'problem' => PackageText::message('naming_ns_empty'),
                'error_code' => ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID,
            ];
        }
        $segments = explode('\\', $trimmed);
        $root = strtolower($segments[0]);
        if (in_array($root, self::RESERVED_PHP_NAMESPACES, true)) {
            return [
                'ok' => false,
                'problem' => PackageText::message('naming_ns_reserved', ['namespace' => $namespace]),
                'error_code' => ErrorCodeRegistry::PLUGIN_NAMESPACE_RESERVED,
            ];
        }
        if ($root !== 'plugin' || count($segments) < 2) {
            return [
                'ok' => false,
                'problem' => PackageText::message('naming_ns_must_start_plugin', ['namespace' => $namespace]),
                'error_code' => ErrorCodeRegistry::PLUGIN_NAMESPACE_RESERVED,
            ];
        }
        foreach ($segments as $segment) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $segment) !== 1) {
                return [
                    'ok' => false,
                    'problem' => PackageText::message('naming_ns_segment_invalid', ['namespace' => $namespace]),
                    'error_code' => ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID,
                ];
            }
        }
        if ($app !== null && $app !== '') {
            $expectedStem = self::compactStemForApp($app);
            if (strtolower($segments[1]) !== $expectedStem) {
                return [
                    'ok' => false,
                    'problem' => PackageText::message('naming_ns_stem_mismatch', [
                        'expected' => $expectedStem,
                        'actual' => $namespace,
                    ]),
                    'error_code' => ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION,
                ];
            }
        }

        return ['ok' => true, 'problem' => null, 'error_code' => null];
    }

    /**
     * 校验目标插件与已有/保留数据插件的规范化标识与表前缀是否冲突或存在包含关系。
     *
     * @param list<string> $occupiedApps 实例内已安装或已卸载但保留数据的其他插件 app 列表
     * @return array{ok: bool, problems: list<string>, error_code: ?string}
     */
    public static function checkCrossPluginConflicts(string $app, array $occupiedApps): array
    {
        $problems = [];
        $targetPrefix = self::expectedTablePrefix($app);
        $targetCompact = self::compactStemForApp($app);

        foreach ($occupiedApps as $other) {
            if ($other === '' || $other === $app) {
                continue;
            }
            $otherPrefix = self::expectedTablePrefix($other);
            $otherCompact = self::compactStemForApp($other);

            if ($targetCompact === $otherCompact) {
                $problems[] = PackageText::message('naming_cross_stem_conflict', ['app' => $app, 'other' => $other]);
                continue;
            }
            if ($targetPrefix === $otherPrefix
                || str_starts_with($targetPrefix, $otherPrefix)
                || str_starts_with($otherPrefix, $targetPrefix)) {
                $problems[] = PackageText::message('naming_cross_prefix_conflict', [
                    'prefix' => $targetPrefix,
                    'other' => $other,
                    'other_prefix' => $otherPrefix,
                ]);
            }
        }

        if ($problems !== []) {
            return [
                'ok' => false,
                'problems' => $problems,
                'error_code' => ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION,
            ];
        }

        return ['ok' => true, 'problems' => [], 'error_code' => null];
    }
}
