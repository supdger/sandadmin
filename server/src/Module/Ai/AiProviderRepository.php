<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Doctrine\DBAL\Connection;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Task\Clock;

/** sand_ai_provider 的双库仓储；密钥密文只进本仓储与解密口，不写日志。 */
final readonly class AiProviderRepository
{
    public function __construct(
        private Connection $connection,
        private Clock $clock,
    ) {
    }

    /** @param array{name:string,driver:string,endpoint:string,model:string,key_ciphertext:string,key_last4:string,status:int} $input */
    public function create(int $id, int $orgId, int $actorId, array $input): AiProviderConfig
    {
        $now = $this->now();
        $this->connection->insert('sand_ai_provider', [
            'id' => $id,
            'org_id' => $orgId,
            'name' => $input['name'],
            'driver' => $input['driver'],
            'endpoint' => $input['endpoint'],
            'model' => $input['model'],
            'key_ciphertext' => $input['key_ciphertext'],
            'key_last4' => $input['key_last4'],
            'status' => $input['status'],
            'version' => 1,
            'created_by' => $actorId,
            'updated_by' => $actorId,
            'create_time' => $now,
            'update_time' => $now,
        ]);
        $created = $this->find($id, $orgId);
        if (!$created instanceof AiProviderConfig) {
            throw new \RuntimeException('provider configuration missing after insert');
        }

        return $created;
    }

    /** @param array{name:string,driver:string,endpoint:string,model:string,key_ciphertext:?string,key_last4:?string,status:?int} $input */
    public function update(AiProviderConfig $current, int $actorId, array $input): AiProviderConfig
    {
        $values = [
            'name' => $input['name'],
            'driver' => $input['driver'],
            'endpoint' => $input['endpoint'],
            'model' => $input['model'],
            'updated_by' => $actorId,
            'update_time' => $this->now(),
        ];
        if ($input['status'] !== null) {
            $values['status'] = $input['status'];
        }
        if ($input['key_ciphertext'] !== null && $input['key_last4'] !== null) {
            $values['key_ciphertext'] = $input['key_ciphertext'];
            $values['key_last4'] = $input['key_last4'];
        }
        $assignments = [];
        $params = [];
        foreach ($values as $column => $value) {
            $assignments[] = $column . ' = :set_' . $column;
            $params['set_' . $column] = $value;
        }
        $params['id'] = $current->id;
        $params['org'] = $current->orgId;
        $params['version'] = $current->version;
        $changed = $this->connection->executeStatement(
            'UPDATE sand_ai_provider SET ' . implode(', ', $assignments) . ', version = version + 1'
            . ' WHERE id = :id AND org_id = :org AND version = :version AND delete_time IS NULL',
            $params,
        );
        if ($changed !== 1) {
            throw AiModuleException::conflict(ErrorText::detail('ai_provider_concurrent_conflict'));
        }
        $fresh = $this->find($current->id, $current->orgId);
        if (!$fresh instanceof AiProviderConfig) {
            throw AiModuleException::notFound();
        }

        return $fresh;
    }

    public function find(int $id, int $orgId): ?AiProviderConfig
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, org_id, name, driver, endpoint, model, key_ciphertext, key_last4, status, version'
            . ' FROM sand_ai_provider WHERE id = :id AND org_id = :org AND delete_time IS NULL',
            ['id' => $id, 'org' => $orgId],
        );

        return is_array($row) ? $this->config($row) : null;
    }

    /** @return list<AiProviderConfig> */
    public function list(int $orgId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, org_id, name, driver, endpoint, model, key_ciphertext, key_last4, status, version'
            . ' FROM sand_ai_provider WHERE org_id = :org AND delete_time IS NULL ORDER BY id DESC',
            ['org' => $orgId],
        );
        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->config($row);
        }

        return $items;
    }

    public function nameExists(int $orgId, string $name, ?int $excludeId = null): bool
    {
        $sql = 'SELECT COUNT(*) FROM sand_ai_provider WHERE org_id = :org AND name = :name AND delete_time IS NULL';
        $params = ['org' => $orgId, 'name' => $name];
        if ($excludeId !== null) {
            $sql .= ' AND id <> :exclude';
            $params['exclude'] = $excludeId;
        }
        $count = $this->connection->fetchOne($sql, $params);

        return is_numeric($count) && (int) $count > 0;
    }

    public function softDelete(AiProviderConfig $config, int $actorId): void
    {
        $now = $this->now();
        // uk(org_id,name) 不含删除状态；控制符墓碑名不可能由接口输入，用来释放原名称。
        $tombstone = "\x1Fdeleted\x1F" . $config->id;
        $changed = $this->connection->executeStatement(
            'UPDATE sand_ai_provider SET name = :name, delete_time = :delete_time, updated_by = :actor, update_time = :update_time'
            . ' WHERE id = :id AND org_id = :org AND delete_time IS NULL',
            ['name' => $tombstone, 'delete_time' => $now, 'actor' => $actorId, 'update_time' => $now, 'id' => $config->id, 'org' => $config->orgId],
        );
        if ($changed !== 1) {
            throw AiModuleException::notFound();
        }
    }

    /** @param array<string, mixed> $row */
    private function config(array $row): AiProviderConfig
    {
        return new AiProviderConfig(
            self::int($row['id'] ?? null),
            self::int($row['org_id'] ?? null),
            self::str($row['name'] ?? null),
            self::str($row['driver'] ?? null),
            self::str($row['endpoint'] ?? null),
            self::str($row['model'] ?? null),
            self::str($row['key_ciphertext'] ?? null),
            self::str($row['key_last4'] ?? null),
            self::int($row['status'] ?? null),
            self::int($row['version'] ?? null),
        );
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }

    private static function int(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new \RuntimeException('database numeric field shape invalid');
        }

        return (int) $value;
    }

    private static function str(mixed $value): string
    {
        if (!is_string($value)) {
            throw new \RuntimeException('database string field shape invalid');
        }

        return $value;
    }
}
