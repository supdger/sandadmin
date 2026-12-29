<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\Mcp\Contract;

use InvalidArgumentException;

/** 模块级共享契约：开发 MCP 与生产 MCP 使用同一份冻结形状。 */
final readonly class ModuleBlueprint
{
    /**
     * @param list<FieldBlueprint> $fields
     * @param array<string, FieldTombstone> $tombstones field_id => 删除墓碑
     * @param list<FixedMetricBlueprint> $fixedMetrics
     */
    public function __construct(
        public string $moduleId,
        public string $schemaVersion,
        public string $name,
        public string $permissionsPrefix,
        public string $menuPath,
        public string $postgresqlTable,
        public string $mysqlTable,
        public string $primaryKeyColumn,
        public string $primaryKeyStrategy,
        public array $fields,
        public array $tombstones,
        public array $fixedMetrics,
        public WriteTier $writeTier,
        public bool $productionEnabled,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $tables = $data['tables'] ?? null;
        if (!is_array($tables)) {
            throw new InvalidArgumentException('tables 必须是对象');
        }
        $primaryKey = $data['primary_key'] ?? null;
        if (!is_array($primaryKey)) {
            throw new InvalidArgumentException('primary_key 必须是对象');
        }

        $fields = [];
        $rawFields = self::requiredArray($data, 'fields');
        foreach ($rawFields as $field) {
            if (!is_array($field)) {
                throw new InvalidArgumentException('fields 的每一项必须是对象');
            }
            $fields[] = FieldBlueprint::fromArray(self::stringKeyedArray($field));
        }

        $tombstones = [];
        $rawTombstones = self::optionalArray($data, 'tombstones');
        foreach ($rawTombstones as $tombstone) {
            if (!is_array($tombstone)) {
                throw new InvalidArgumentException('tombstones 的每一项必须是对象');
            }
            $tombstoneModel = FieldTombstone::fromArray(self::stringKeyedArray($tombstone));
            if (isset($tombstones[$tombstoneModel->fieldId])) {
                throw new InvalidArgumentException('重复墓碑 field_id：' . $tombstoneModel->fieldId);
            }
            $tombstones[$tombstoneModel->fieldId] = $tombstoneModel;
        }

        $metrics = [];
        $rawMetrics = self::optionalArray($data, 'fixed_metrics');
        foreach ($rawMetrics as $metric) {
            if (!is_array($metric)) {
                throw new InvalidArgumentException('fixed_metrics 的每一项必须是对象');
            }
            $metrics[] = FixedMetricBlueprint::fromArray(self::stringKeyedArray($metric));
        }

        $writeTierValue = self::requiredString($data, 'write_tier');
        $writeTier = WriteTier::tryFrom($writeTierValue);
        if (!$writeTier instanceof WriteTier) {
            throw new InvalidArgumentException('write_tier 不是合法写档位');
        }
        $productionEnabled = array_key_exists('production_enabled', $data) ? $data['production_enabled'] : false;
        if (!is_bool($productionEnabled)) {
            throw new InvalidArgumentException('production_enabled 必须是布尔值');
        }

        return new self(
            self::requiredString($data, 'module_id'),
            self::requiredString($data, 'schema_version'),
            self::requiredString($data, 'name'),
            self::requiredString($data, 'permissions_prefix'),
            self::requiredString($data, 'menu_path'),
            self::nestedString($tables, 'postgresql', 'tables.postgresql'),
            self::nestedString($tables, 'mysql', 'tables.mysql'),
            self::nestedString($primaryKey, 'column', 'primary_key.column'),
            self::nestedString($primaryKey, 'strategy', 'primary_key.strategy'),
            $fields,
            $tombstones,
            $metrics,
            $writeTier,
            $productionEnabled,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $fields = [];
        foreach ($this->fields as $field) {
            $fields[] = $field->toArray();
        }
        $tombstones = [];
        foreach ($this->tombstones as $tombstone) {
            $tombstones[] = $tombstone->toArray();
        }
        $metrics = [];
        foreach ($this->fixedMetrics as $metric) {
            $metrics[] = $metric->toArray();
        }

        return [
            'module_id' => $this->moduleId,
            'schema_version' => $this->schemaVersion,
            'name' => $this->name,
            'permissions_prefix' => $this->permissionsPrefix,
            'menu_path' => $this->menuPath,
            'tables' => [
                'postgresql' => $this->postgresqlTable,
                'mysql' => $this->mysqlTable,
            ],
            'primary_key' => [
                'column' => $this->primaryKeyColumn,
                'strategy' => $this->primaryKeyStrategy,
            ],
            'fields' => $fields,
            'tombstones' => $tombstones,
            'fixed_metrics' => $metrics,
            'write_tier' => $this->writeTier->value,
            'production_enabled' => $this->productionEnabled,
        ];
    }

    /** @param array<string, mixed> $data */
    private static function requiredString(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new InvalidArgumentException($key . ' 必须是非空字符串');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<mixed>
     */
    private static function requiredArray(array $data, string $key): array
    {
        $value = $data[$key] ?? null;
        if (!is_array($value)) {
            throw new InvalidArgumentException($key . ' 必须是数组');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<mixed>
     */
    private static function optionalArray(array $data, string $key): array
    {
        if (!array_key_exists($key, $data)) {
            return [];
        }
        $value = $data[$key];
        if (!is_array($value)) {
            throw new InvalidArgumentException($key . ' 必须是数组');
        }

        return $value;
    }

    /**
     * @param array<mixed, mixed> $data
     * @return array<string, mixed>
     */
    private static function stringKeyedArray(array $data): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    /** @param array<mixed> $data */
    private static function nestedString(array $data, string $key, string $label): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new InvalidArgumentException($label . ' 必须是非空字符串');
        }

        return $value;
    }
}
