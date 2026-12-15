<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandSpatial\Floorplan\Infra;

use Doctrine\DBAL\Connection;

/** 楼层平面图仓储：显式列清单，业务层不拼 SQL。 */
final class FloorPlanStore
{
    private const PLAN_COLUMNS = 'id, floor_node_id, bg_file_id, bg_image_url, aspect_ratio, version, layout_json, create_time, update_time';
    private const BINDING_COLUMNS = 'id, floor_plan_id, floor_node_id, region_key, room_node_id, area_ratio, create_time, update_time';
    private const REVISION_COLUMNS = 'id, floor_plan_id, version, bg_file_id, bg_image_url, aspect_ratio, layout_json, bindings_json, saved_by, create_time';

    public function __construct(private readonly Connection $connection)
    {
    }

    /** @return array<string, mixed>|null */
    public function findPlan(int $floorNodeId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT ' . self::PLAN_COLUMNS . ' FROM spatial_floor_plans WHERE floor_node_id = ?',
            [$floorNodeId],
        );

        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed> $row */
    public function insertPlan(array $row): void
    {
        $this->connection->insert('spatial_floor_plans', $row);
    }

    /** @param array<string, mixed> $patch */
    public function updatePlan(int $planId, int $expectedVersion, array $patch, string $time): bool
    {
        $sets = [];
        $params = [];
        foreach (['bg_file_id', 'bg_image_url', 'aspect_ratio', 'layout_json'] as $field) {
            if (!array_key_exists($field, $patch)) {
                continue;
            }
            $sets[] = $field . ' = ?';
            $params[] = $patch[$field];
        }
        if ($sets === []) {
            return false;
        }
        $params[] = $time;
        $params[] = $planId;
        $params[] = $expectedVersion;
        $changed = $this->connection->executeStatement(
            'UPDATE spatial_floor_plans SET ' . implode(', ', $sets)
            . ', version = version + 1, update_time = ? WHERE id = ? AND version = ?',
            $params,
        );

        return $changed === 1;
    }

    /** @return list<array<string, mixed>> */
    public function bindingsOf(int $planId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT ' . self::BINDING_COLUMNS . ' FROM spatial_floor_plan_bindings WHERE floor_plan_id = ? ORDER BY region_key ASC',
            [$planId],
        );

        return $rows;
    }

    /** @param list<array<string, mixed>> $rows */
    public function replaceBindings(int $planId, array $rows): void
    {
        $this->connection->executeStatement(
            'DELETE FROM spatial_floor_plan_bindings WHERE floor_plan_id = ?',
            [$planId],
        );
        foreach ($rows as $row) {
            $this->connection->insert('spatial_floor_plan_bindings', $row);
        }
    }

    /** 返回房间已绑定的其他平面图编号；没有返回 null。 */
    public function planIdUsingRoom(int $roomNodeId, ?int $excludingPlanId): ?int
    {
        $sql = 'SELECT floor_plan_id FROM spatial_floor_plan_bindings WHERE room_node_id = ?';
        $params = [$roomNodeId];
        if ($excludingPlanId !== null) {
            $sql .= ' AND floor_plan_id <> ?';
            $params[] = $excludingPlanId;
        }
        $value = $this->connection->fetchOne($sql, $params);

        if ($value === false || $value === null) {
            return null;
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }
        throw new \RuntimeException('数据库整数字段格式异常');
    }

    /** @param array<string, mixed> $row */
    public function insertRevision(array $row): void
    {
        $this->connection->insert('spatial_floor_plan_revisions', $row);
    }

    /** @return list<array<string, mixed>> */
    public function revisionsOf(int $planId, int $limit = 20): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT ' . self::REVISION_COLUMNS . ' FROM spatial_floor_plan_revisions'
            . ' WHERE floor_plan_id = ? ORDER BY version DESC, id DESC LIMIT ' . max(1, $limit),
            [$planId],
        );

        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function findRevision(int $planId, int $revisionId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT ' . self::REVISION_COLUMNS . ' FROM spatial_floor_plan_revisions WHERE floor_plan_id = ? AND id = ?',
            [$planId, $revisionId],
        );

        return is_array($row) ? $row : null;
    }

    /** 同一事务内保留版本号最大的 20 条，多出的旧快照物理删除。 */
    public function pruneRevisions(int $planId, int $keep = 20): void
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id FROM spatial_floor_plan_revisions WHERE floor_plan_id = ? ORDER BY version DESC, id DESC',
            [$planId],
        );
        $obsolete = [];
        foreach ($rows as $index => $row) {
            if ($index >= $keep) {
                $rawId = $row['id'];
                if (is_int($rawId)) {
                    $obsolete[] = $rawId;
                } elseif (is_string($rawId) && ctype_digit($rawId)) {
                    $obsolete[] = (int) $rawId;
                } else {
                    throw new \RuntimeException('数据库整数字段格式异常');
                }
            }
        }
        foreach ($obsolete as $id) {
            $this->connection->executeStatement(
                'DELETE FROM spatial_floor_plan_revisions WHERE floor_plan_id = ? AND id = ?',
                [$planId, $id],
            );
        }
    }
}
