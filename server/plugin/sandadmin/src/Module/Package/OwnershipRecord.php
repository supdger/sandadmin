<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * sand_system_plugin_object 数据库对象所有权登记条目（P0-08 红线）。
 * 仅由宿主根据已验证迁移的实际创建结果登记，严禁通过插件自报前缀推导删表权。
 */
final readonly class OwnershipRecord
{
    public const STATE_ACTIVE = 'active';
    public const STATE_RETAINED = 'retained';
    public const STATE_PURGED = 'purged';

    public function __construct(
        public string $pluginCode,
        public string $connectionName,
        public string $databaseIdentity,
        public string $schemaName,
        public string $objectType,
        public string $objectName,
        public string $migrationNamespace,
        public string $migrationVersion,
        public string $definitionHash,
        public ?int $createdRequestId = null,
        public string $ownershipState = self::STATE_ACTIVE,
    ) {
    }

    /** 全实例唯一标识（对应唯一约束 database_identity + schema_name + object_type + object_name）。 */
    public function uniqueKey(): string
    {
        return strtolower($this->databaseIdentity)
            . ':' . strtolower($this->schemaName)
            . ':' . strtolower($this->objectType)
            . ':' . strtolower($this->objectName);
    }

    public function withState(string $state): self
    {
        return new self(
            pluginCode: $this->pluginCode,
            connectionName: $this->connectionName,
            databaseIdentity: $this->databaseIdentity,
            schemaName: $this->schemaName,
            objectType: $this->objectType,
            objectName: $this->objectName,
            migrationNamespace: $this->migrationNamespace,
            migrationVersion: $this->migrationVersion,
            definitionHash: $this->definitionHash,
            createdRequestId: $this->createdRequestId,
            ownershipState: $state,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'plugin_code' => $this->pluginCode,
            'connection_name' => $this->connectionName,
            'database_identity' => $this->databaseIdentity,
            'schema_name' => $this->schemaName,
            'object_type' => $this->objectType,
            'object_name' => $this->objectName,
            'migration_namespace' => $this->migrationNamespace,
            'migration_version' => $this->migrationVersion,
            'definition_hash' => $this->definitionHash,
            'created_request_id' => $this->createdRequestId,
            'ownership_state' => $this->ownershipState,
        ];
    }

    /** @param array<string, mixed> $row */
    public static function fromArray(array $row): self
    {
        return new self(
            pluginCode: is_string($row['plugin_code'] ?? null) ? $row['plugin_code'] : '',
            connectionName: is_string($row['connection_name'] ?? null) ? $row['connection_name'] : 'default',
            databaseIdentity: is_string($row['database_identity'] ?? null) ? $row['database_identity'] : '',
            schemaName: is_string($row['schema_name'] ?? null) ? $row['schema_name'] : 'public',
            objectType: is_string($row['object_type'] ?? null) ? $row['object_type'] : 'table',
            objectName: is_string($row['object_name'] ?? null) ? $row['object_name'] : '',
            migrationNamespace: is_string($row['migration_namespace'] ?? null) ? $row['migration_namespace'] : '',
            migrationVersion: is_string($row['migration_version'] ?? null) ? $row['migration_version'] : '0000',
            definitionHash: is_string($row['definition_hash'] ?? null) ? $row['definition_hash'] : '',
            createdRequestId: is_numeric($row['created_request_id'] ?? null) ? (int) $row['created_request_id'] : null,
            ownershipState: is_string($row['ownership_state'] ?? null) ? $row['ownership_state'] : self::STATE_ACTIVE,
        );
    }
}
