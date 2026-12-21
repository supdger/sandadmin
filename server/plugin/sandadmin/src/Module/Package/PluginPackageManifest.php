<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Contract\KernelApi\KernelApiVersion;

/**
 * 发行包 manifest.json 里安装闸消费的字段（D02 / P0-08 / P0-14）。
 * menus/locales/frontend 等宿主消费段不在这里校验，由 PluginManifestLoader 各自容错读取。
 *
 * 关键规则：
 * - kernel_api_min 必填，同主版本向上兼容；kernel_api_max 可选，仅在存在明确不兼容上限时声明；
 * - databases 必填（pgsql/mysql 非空子集），database_requirements 按方言声明版本下限与必选/可选扩展；
 * - requires 无依赖时省略，禁止写空对象 {}，区间支持 "min,max" 或单下限 "min"；
 * - app、namespace、table_prefix 均经 PluginNamingGuard 核验，禁止占用保留词或自报任意表前缀；
 * - migrations 受控声明 namespace（必须等于 app）与方言 directories。
 */
final class PluginPackageManifest
{
    /**
     * @param list<string> $databases
     * @param array<string, string> $requires
     * @param array<string, PluginDatabaseRequirement> $databaseRequirements
     */
    public function __construct(
        public readonly string $app,
        public readonly string $version,
        public readonly string $kernelApiMin,
        public readonly string $kernelApiMax,
        public readonly array $databases,
        public readonly array $requires,
        public readonly ?string $declaredApiMax = null,
        public readonly array $databaseRequirements = [],
        public readonly ?string $phpNamespace = null,
        public readonly ?string $sourceDir = null,
        public readonly ?string $tablePrefix = null,
        public readonly ?PluginMigrationsDecl $migrations = null,
    ) {
    }

    /**
     * 逐字段校验并攒问题清单，不抛异常；有问题时 manifest 为 null。
     *
     * @return array{manifest: ?self, problems: list<string>, error_code: ?string}
     */
    public static function parse(string $json): array
    {
        $problems = [];
        $errorCode = null;
        $data = json_decode($json, true);
        if (!is_array($data) || array_is_list($data)) {
            return [
                'manifest' => null,
                'problems' => ['manifest.json 不是合法的 JSON 对象'],
                'error_code' => ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID,
            ];
        }

        $app = $data['app'] ?? null;
        if (!is_string($app)) {
            $problems[] = 'manifest.app 缺失或不是连字符小写标识';
            $app = '';
        } else {
            $appCheck = PluginNamingGuard::validateApp($app);
            if (!$appCheck['ok'] && $appCheck['problem'] !== null) {
                $problems[] = $appCheck['problem'];
                $errorCode = $appCheck['error_code'];
            }
        }

        $version = $data['version'] ?? null;
        if (!is_string($version) || !KernelApiVersion::isSemver($version)) {
            $problems[] = 'manifest.version 缺失或不是语义化版本';
            $version = '0.0.0';
        }

        $min = $data['kernel_api_min'] ?? null;
        if (!is_string($min) || !KernelApiVersion::isSemver($min)) {
            $problems[] = 'manifest.kernel_api_min 缺失或不是语义化版本';
            $min = '0.0.0';
        }

        $declaredMax = null;
        $effectiveMax = '0.0.0';
        if (array_key_exists('kernel_api_max', $data) && $data['kernel_api_max'] !== null) {
            $rawMax = $data['kernel_api_max'];
            if (!is_string($rawMax) || !KernelApiVersion::isSemver($rawMax)) {
                $problems[] = PackageText::message('manifest_kernel_max_invalid');
            } else {
                $declaredMax = $rawMax;
                $effectiveMax = $rawMax;
                if (KernelApiVersion::isSemver($min) && !self::validRange($min, $rawMax)) {
                    $problems[] = 'manifest.kernel_api 区间非法：须 min ≤ max 且不跨主版本';
                }
            }
        } elseif (KernelApiVersion::isSemver($min)) {
            // 未显式声明 kernel_api_max 时按同主版本向上兼容（保持 string 类型兼容现有调用方）
            $effectiveMax = explode('.', $min)[0] . '.999999.999999';
        }

        $databases = [];
        $rawDatabases = $data['databases'] ?? null;
        if (!is_array($rawDatabases) || !array_is_list($rawDatabases) || $rawDatabases === []) {
            $problems[] = 'manifest.databases 缺失或不是非空列表';
        } else {
            foreach ($rawDatabases as $item) {
                if (!is_string($item) || !in_array($item, ['pgsql', 'mysql'], true)) {
                    $problems[] = 'manifest.databases 只允许 pgsql/mysql 子集';
                    continue;
                }
                $databases[] = $item;
            }
        }
        $databases = array_values(array_unique($databases));

        $databaseRequirements = [];
        foreach ($databases as $driver) {
            $databaseRequirements[$driver] = PluginDatabaseRequirement::defaultFor($driver);
        }
        if (array_key_exists('database_requirements', $data) && $data['database_requirements'] !== null) {
            $rawReqs = $data['database_requirements'];
            if (!is_array($rawReqs) || array_is_list($rawReqs)) {
                $problems[] = PackageText::message('manifest_db_reqs_not_object');
            } else {
                foreach ($rawReqs as $driver => $spec) {
                    if (!is_string($driver) || !in_array($driver, ['pgsql', 'mysql'], true)) {
                        $problems[] = PackageText::message('manifest_db_reqs_driver_invalid');
                        continue;
                    }
                    if ($databases !== [] && !in_array($driver, $databases, true)) {
                        $problems[] = PackageText::message('manifest_db_reqs_driver_undeclared', ['driver' => $driver]);
                        continue;
                    }
                    if (!is_array($spec) || array_is_list($spec)) {
                        $problems[] = PackageText::message('manifest_db_reqs_spec_not_object', ['driver' => $driver]);
                        continue;
                    }
                    $parsedReq = PluginDatabaseRequirement::parse($driver, $spec);
                    if ($parsedReq['requirement'] === null) {
                        $problems = array_merge($problems, $parsedReq['problems']);
                        $errorCode ??= ErrorCodeRegistry::PLUGIN_DB_INCOMPATIBLE;
                        continue;
                    }
                    $databaseRequirements[$driver] = $parsedReq['requirement'];
                }
            }
        }

        $phpNamespace = null;
        if (array_key_exists('namespace', $data) && $data['namespace'] !== null) {
            $rawNamespace = $data['namespace'];
            if (!is_string($rawNamespace) || !str_ends_with($rawNamespace, '\\')) {
                $problems[] = PackageText::message('manifest_namespace_invalid');
            } else {
                $nsCheck = PluginNamingGuard::validatePhpNamespace($rawNamespace, $app !== '' ? $app : null);
                if (!$nsCheck['ok'] && $nsCheck['problem'] !== null) {
                    $problems[] = $nsCheck['problem'];
                    $errorCode ??= $nsCheck['error_code'];
                } else {
                    $phpNamespace = $rawNamespace;
                }
            }
        }

        $sourceDir = null;
        if (array_key_exists('source_dir', $data) && $data['source_dir'] !== null) {
            $rawSourceDir = $data['source_dir'];
            if (!is_string($rawSourceDir) || $rawSourceDir !== 'src') {
                $problems[] = PackageText::message('manifest_source_dir_invalid');
            } else {
                $sourceDir = $rawSourceDir;
            }
        }

        $tablePrefix = null;
        if (array_key_exists('table_prefix', $data) && $data['table_prefix'] !== null) {
            $rawPrefix = $data['table_prefix'];
            if (!is_string($rawPrefix) || $rawPrefix === '') {
                $problems[] = PackageText::message('manifest_table_prefix_invalid');
            } elseif ($app !== '') {
                $prefixCheck = PluginNamingGuard::validateTablePrefix($app, $rawPrefix);
                if (!$prefixCheck['ok'] && $prefixCheck['problem'] !== null) {
                    $problems[] = $prefixCheck['problem'];
                    $errorCode ??= $prefixCheck['error_code'];
                } else {
                    $tablePrefix = $rawPrefix;
                }
            }
        }

        $migrations = null;
        if (array_key_exists('migrations', $data) && $data['migrations'] !== null && $data['migrations'] !== []) {
            $parsedMigrations = PluginMigrationsDecl::parse($data['migrations'], $app, $databases);
            if ($parsedMigrations['migrations'] === null) {
                $problems = array_merge($problems, $parsedMigrations['problems']);
                $errorCode ??= $parsedMigrations['error_code'] ?? ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN;
            } else {
                $migrations = $parsedMigrations['migrations'];
            }
        }

        $requires = [];
        if (array_key_exists('requires', $data) && $data['requires'] !== null) {
            $rawRequires = $data['requires'];
            if (!is_array($rawRequires) || array_is_list($rawRequires)) {
                $problems[] = PackageText::message('manifest_requires_not_object');
            } else {
                foreach ($rawRequires as $dep => $range) {
                    if (!is_string($dep)) {
                        $problems[] = 'manifest.requires 的插件标识非法';
                        continue;
                    }
                    $depCheck = PluginNamingGuard::validateApp($dep);
                    if (!$depCheck['ok']) {
                        $problems[] = PackageText::message('manifest_requires_dep_invalid', ['dep' => $dep]);
                        continue;
                    }
                    if ($app !== '' && $dep === $app) {
                        $problems[] = PackageText::message('manifest_requires_self', ['dep' => $dep]);
                        continue;
                    }
                    if (!is_string($range) || !self::validRangeText($range)) {
                        $problems[] = PackageText::message('manifest_requires_range_invalid', ['dep' => $dep]);
                        continue;
                    }
                    $requires[$dep] = $range;
                }
            }
        }

        if ($problems !== []) {
            return [
                'manifest' => null,
                'problems' => $problems,
                'error_code' => $errorCode ?? ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID,
            ];
        }

        return [
            'manifest' => new self(
                $app,
                $version,
                $min,
                $effectiveMax,
                $databases,
                $requires,
                $declaredMax,
                $databaseRequirements,
                $phpNamespace,
                $sourceDir,
                $tablePrefix,
                $migrations,
            ),
            'problems' => [],
            'error_code' => null,
        ];
    }

    /** 取得指定驱动的数据库兼容要求；未声明该驱动时返回 null。 */
    public function requirementFor(string $driver): ?PluginDatabaseRequirement
    {
        return $this->databaseRequirements[strtolower($driver)] ?? null;
    }

    /** 宿主按 app 统一计算的表前缀（权威值，不以插件自报为准）。 */
    public function expectedTablePrefix(): string
    {
        return PluginNamingGuard::expectedTablePrefix($this->app);
    }

    /**
     * 导出所有数据库声明快照（适合持久化至 sand_system_plugin.database_requirements）。
     *
     * @return array<string, array{min_version: string, extensions: array{required: list<string>, optional: list<string>}}>
     */
    public function databaseRequirementsArray(): array
    {
        $out = [];
        foreach ($this->databaseRequirements as $driver => $requirement) {
            $out[$driver] = $requirement->toArray();
        }

        return $out;
    }

    /** 区间两个端点都是合法语义化版本、min ≤ max 且同主版本。 */
    private static function validRange(string $min, string $max): bool
    {
        return KernelApiVersion::compare($min, $max) <= 0
            && explode('.', $min)[0] === explode('.', $max)[0];
    }

    private static function validRangeText(string $range): bool
    {
        $ends = explode(',', $range);
        if (count($ends) === 1) {
            return KernelApiVersion::isSemver(trim($ends[0]));
        }
        if (count($ends) !== 2) {
            return false;
        }
        $min = trim($ends[0]);
        $max = trim($ends[1]);

        return KernelApiVersion::isSemver($min) && KernelApiVersion::isSemver($max)
            && self::validRange($min, $max);
    }
}
