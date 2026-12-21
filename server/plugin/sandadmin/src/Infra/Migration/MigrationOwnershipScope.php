<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

/**
 * 迁移对象所有权边界：宿主独占 sand_system_*，插件仅允许由宿主统一推导的词干前缀。
 * 插件清单只能提出声明，实际合法前缀与保留词由宿主内核强校验，禁止越界。
 */
final readonly class MigrationOwnershipScope
{
    /** 宿主保留的命名空间标识，插件不得占用。 */
    public const RESERVED_NAMESPACES = [
        'host',
        'system',
        'sandadmin',
        'sand-system',
        'sand_system',
    ];

    /** 宿主保留的表前缀，插件对象清单与迁移 SQL 严禁触及。 */
    public const HOST_TABLE_PREFIX = 'sand_system_';

    /**
     * @param 'host'|'plugin' $ownerType
     * @param list<string> $forbiddenPrefixes
     * @param list<string> $ownedObjects
     */
    private function __construct(
        public string $ownerType,
        public string $namespace,
        public string $allowedTablePrefix,
        public array $forbiddenPrefixes,
        public array $ownedObjects = [],
    ) {
    }

    /** @param list<string> $ownedObjects */
    public static function forHost(array $ownedObjects = []): self
    {
        return new self(
            ownerType: 'host',
            namespace: 'host',
            allowedTablePrefix: self::HOST_TABLE_PREFIX,
            forbiddenPrefixes: [],
            ownedObjects: array_values(array_unique($ownedObjects)),
        );
    }

    /**
     * 按 P0-08 词干规则为插件推导唯一合法表前缀（例如 sand-ai -> sand_ai_）。
     *
     * @param list<string> $ownedObjects
     */
    public static function forPlugin(string $namespace, ?string $declaredPrefix = null, array $ownedObjects = []): self
    {
        $normalized = strtolower(trim($namespace));
        if (preg_match('/^[a-z][a-z0-9\-]{1,63}$/', $normalized) !== 1 || str_ends_with($normalized, '-')) {
            throw new \InvalidArgumentException("插件迁移命名空间非法：{$namespace}");
        }
        if (in_array($normalized, self::RESERVED_NAMESPACES, true)
            || str_starts_with($normalized, 'sand-system')
            || str_starts_with($normalized, 'system-')) {
            throw new \InvalidArgumentException("插件迁移命名空间占用宿主保留标识：{$namespace}");
        }

        $expectedPrefix = self::derivePluginTablePrefix($normalized);
        if ($declaredPrefix !== null && $declaredPrefix !== $expectedPrefix) {
            throw new \InvalidArgumentException(
                "插件 {$namespace} 声明的表前缀 {$declaredPrefix} 与宿主推导前缀 {$expectedPrefix} 不一致"
            );
        }

        return new self(
            ownerType: 'plugin',
            namespace: $normalized,
            allowedTablePrefix: $expectedPrefix,
            forbiddenPrefixes: [self::HOST_TABLE_PREFIX],
            ownedObjects: array_values(array_unique($ownedObjects)),
        );
    }

    public static function derivePluginTablePrefix(string $namespace): string
    {
        return str_replace('-', '_', $namespace) . '_';
    }

    public function isHost(): bool
    {
        return $this->ownerType === 'host';
    }

    public function isPlugin(): bool
    {
        return $this->ownerType === 'plugin';
    }

    public function allowsTableName(string $tableName): bool
    {
        $lower = strtolower($tableName);
        if ($this->isHost()) {
            return true;
        }
        foreach ($this->forbiddenPrefixes as $forbidden) {
            if (str_starts_with($lower, $forbidden)) {
                return false;
            }
        }

        return str_starts_with($lower, $this->allowedTablePrefix)
            && strlen($lower) > strlen($this->allowedTablePrefix);
    }

    /**
     * 校验规范化对象键（table:schema.name / sequence:schema.name）是否属于当前所有权范围。
     */
    public function allowsObjectKey(string $objectKey): bool
    {
        if ($this->isHost()) {
            return true;
        }
        $dot = strrpos($objectKey, '.');
        $name = $dot === false ? $objectKey : substr($objectKey, $dot + 1);

        return $this->allowsTableName($name);
    }
}
