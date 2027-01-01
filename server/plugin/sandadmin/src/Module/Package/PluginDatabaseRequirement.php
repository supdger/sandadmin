<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 单个数据库方言的兼容要求：版本下限（如 pgsql 15、mysql 8.4）
 * 以及必选扩展、可选扩展清单。
 */
final class PluginDatabaseRequirement
{
    public const PGSQL_FLOOR = '15';
    public const MYSQL_FLOOR = '8.4';

    /**
     * @param list<string> $requiredExtensions
     * @param list<string> $optionalExtensions
     */
    public function __construct(
        public readonly string $driver,
        public readonly string $minVersion,
        public readonly array $requiredExtensions = [],
        public readonly array $optionalExtensions = [],
    ) {
    }

    /** 未显式声明 database_requirements 时按宿主底线补齐默认要求。 */
    public static function defaultFor(string $driver): self
    {
        return new self($driver, self::driverFloor($driver));
    }

    public static function driverFloor(string $driver): string
    {
        return $driver === 'mysql' ? self::MYSQL_FLOOR : self::PGSQL_FLOOR;
    }

    /**
     * 校验版本号文本格式（接受 X、X.Y 或 X.Y.Z 纯非负整数段）。
     */
    public static function validVersion(string $version): bool
    {
        return preg_match('/^(0|[1-9]\d*)(\.(0|[1-9]\d*)){0,2}$/', $version) === 1;
    }

    /**
     * 比较两个数据库版本号（按主、次、修订三段补零后逐段数值比较）。
     */
    public static function compareVersions(string $candidate, string $required): int
    {
        $left = self::versionParts($candidate);
        $right = self::versionParts($required);
        for ($i = 0; $i < 3; $i++) {
            if ($left[$i] !== $right[$i]) {
                return $left[$i] <=> $right[$i];
            }
        }

        return 0;
    }

    /**
     * 校验扩展名称格式（如 pgvector、uuid-ossp、pg_trgm）。
     */
    public static function validExtensionName(string $name): bool
    {
        return preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}$/', $name) === 1;
    }

    /**
     * 从任意数组段解析并校验驱动要求，问题攒清单不抛异常。
     *
     * @param array<mixed> $raw
     * @return array{requirement: ?self, problems: list<string>}
     */
    public static function parse(string $driver, array $raw): array
    {
        $problems = [];
        if (!in_array($driver, ['pgsql', 'mysql'], true)) {
            return [
                'requirement' => null,
                'problems' => [PackageText::message('db_req_unsupported_driver', ['driver' => $driver])],
            ];
        }

        $minVersion = $raw['min_version'] ?? self::driverFloor($driver);
        if (!is_string($minVersion) || !self::validVersion($minVersion)) {
            $problems[] = PackageText::message('db_req_min_version_invalid', ['driver' => $driver]);
            $minVersion = self::driverFloor($driver);
        } elseif (self::compareVersions($minVersion, self::driverFloor($driver)) < 0) {
            $problems[] = PackageText::message('db_req_min_version_below_floor', [
                'driver' => $driver,
                'floor' => self::driverFloor($driver),
            ]);
        }

        $required = [];
        $optional = [];
        $extensions = $raw['extensions'] ?? null;
        if ($extensions !== null) {
            if (!is_array($extensions) || array_is_list($extensions)) {
                $problems[] = PackageText::message('db_req_extensions_not_object', ['driver' => $driver]);
            } else {
                $required = self::parseExtensionList(
                    $extensions['required'] ?? [],
                    'database_requirements.' . $driver . '.extensions.required',
                    $problems,
                );
                $optional = self::parseExtensionList(
                    $extensions['optional'] ?? [],
                    'database_requirements.' . $driver . '.extensions.optional',
                    $problems,
                );
            }
        }

        if ($problems !== []) {
            return ['requirement' => null, 'problems' => $problems];
        }

        return [
            'requirement' => new self($driver, $minVersion, $required, $optional),
            'problems' => [],
        ];
    }

    /**
     * 导出为可持久化至 sand_system_plugin.database_requirements 的结构化数组。
     *
     * @return array{min_version: string, extensions: array{required: list<string>, optional: list<string>}}
     */
    public function toArray(): array
    {
        return [
            'min_version' => $this->minVersion,
            'extensions' => [
                'required' => $this->requiredExtensions,
                'optional' => $this->optionalExtensions,
            ],
        ];
    }

    /**
     * @param list<string> $problems
     * @return list<string>
     */
    private static function parseExtensionList(mixed $raw, string $field, array &$problems): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            $problems[] = PackageText::message('db_req_extension_list_invalid', ['field' => $field]);

            return [];
        }
        $list = [];
        foreach ($raw as $item) {
            if (!is_string($item) || !self::validExtensionName($item)) {
                $problems[] = PackageText::message('db_req_extension_name_invalid', ['field' => $field]);
                continue;
            }
            $list[] = strtolower($item);
        }

        return array_values(array_unique($list));
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function versionParts(string $version): array
    {
        // 从数据库版本串（如 "15.4 (Debian 15.4-1)" 或 "8.4.3-log"）提取前 3 段数字
        if (preg_match('/^(\d+)(?:\.(\d+))?(?:\.(\d+))?/', trim($version), $matches) !== 1) {
            return [0, 0, 0];
        }

        return [
            (int) $matches[1],
            isset($matches[2]) ? (int) $matches[2] : 0,
            isset($matches[3]) ? (int) $matches[3] : 0,
        ];
    }
}
