<?php

declare(strict_types=1);

namespace plugin\sandoa\app\spatial;

use plugin\sandoa\app\contract\SpatialUsageBridgeInterface;

/**
 * spatial_usage_registry 已存在时同事务写入；不存在时安静降级。
 * 字段读取只做白名单适配，避免把 sand-spatial 的演进细节硬编码进业务服务。
 */
final class SpatialUsageBridge implements SpatialUsageBridgeInterface
{
    /** @var array<string, list<string>|false> */
    private array $columns = [];

    public function register(\PDO $pdo, int $nodeId, string $resourceType, int $resourceId, string $lockLevel): bool
    {
        $columns = $this->columns($pdo);
        if ($columns === false) {
            return false;
        }
        $values = [
            'spatial_node_id' => $nodeId,
            'node_id' => $nodeId,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'lock_level' => $lockLevel,
            'create_time' => gmdate('Y-m-d H:i:s'),
        ];
        $names = [];
        $params = [];
        foreach ($values as $name => $value) {
            if (in_array($name, $columns, true)) {
                $names[] = $name;
                $params[] = $value;
            }
        }
        foreach (['spatial_node_id', 'resource_type', 'resource_id', 'lock_level'] as $required) {
            if (!in_array($required, $names, true)) {
                return false;
            }
        }
        $marks = implode(',', array_fill(0, count($names), '?'));
        $sql = 'INSERT INTO spatial_usage_registry (' . implode(',', $names) . ') VALUES (' . $marks . ')';
        $statement = $pdo->prepare($sql);
        $statement->execute($params);

        return true;
    }

    public function release(\PDO $pdo, int $nodeId, string $resourceType, int $resourceId): bool
    {
        $columns = $this->columns($pdo);
        if ($columns === false) {
            return false;
        }
        $releasedColumn = in_array('released_at', $columns, true) ? 'released_at' : (in_array('release_time', $columns, true) ? 'release_time' : null);
        if ($releasedColumn === null || !in_array('spatial_node_id', $columns, true)) {
            return false;
        }
        $sql = 'UPDATE spatial_usage_registry SET ' . $releasedColumn . ' = ?'
            . ' WHERE spatial_node_id = ? AND resource_type = ? AND resource_id = ? AND ' . $releasedColumn . ' IS NULL';
        $statement = $pdo->prepare($sql);
        $statement->execute([gmdate('Y-m-d H:i:s'), $nodeId, $resourceType, $resourceId]);

        return true;
    }

    /** @return list<string>|false */
    private function columns(\PDO $pdo): array|false
    {
        $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $key = is_string($driver) ? $driver : 'unknown';
        if (array_key_exists($key, $this->columns)) {
            return $this->columns[$key];
        }
        $columns = [];
        try {
            if ($key === 'sqlite') {
                $rows = $pdo->query('PRAGMA table_info(spatial_usage_registry)')->fetchAll(\PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    if (is_string($row['name'] ?? null)) {
                        $columns[] = $row['name'];
                    }
                }
            } elseif ($key === 'mysql') {
                $rows = $pdo->query('SHOW COLUMNS FROM spatial_usage_registry')->fetchAll(\PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    if (is_string($row['Field'] ?? null)) {
                        $columns[] = $row['Field'];
                    }
                }
            } elseif ($key === 'pgsql') {
                $statement = $pdo->prepare("SELECT column_name FROM information_schema.columns WHERE table_name = 'spatial_usage_registry'");
                $statement->execute();
                foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    if (is_string($row['column_name'] ?? null)) {
                        $columns[] = $row['column_name'];
                    }
                }
            }
        } catch (\PDOException) {
            $columns = [];
        }
        $result = $columns === [] ? false : array_values(array_unique($columns));
        $this->columns[$key] = $result;

        return $result;
    }
}
