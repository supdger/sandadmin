<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Config;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Id\SnowflakeIssuer;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Module\Config\ConfigScope;
use Sandadmin\Module\Config\ConfigStore;

/** 双库配置存储；表结构见 server/docs/config-transfer-contract.md 的候选迁移草案。 */
final class DbalConfigStore implements ConfigStore
{
    private ?SqlDialect $dialect = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly SnowflakeIssuer $ids,
    ) {
    }

    public function read(ConfigScope $scope, string $key): ?string
    {
        $value = $this->connection->fetchOne(
            'SELECT value_text FROM sand_system_config_value'
            . ' WHERE scope = :scope AND owner_key = :owner_key AND config_key = :config_key AND delete_time IS NULL',
            $this->params($scope, $key),
        );

        return is_string($value) ? $value : null;
    }

    public function write(ConfigScope $scope, string $key, string $encoded): void
    {
        $this->connection->transactional(function () use ($scope, $key, $encoded): void {
            $this->insertEvent($scope, $key, 'write');
            $sql = 'INSERT INTO sand_system_config_value (scope, owner_key, config_key, value_text)'
                . ' VALUES (:scope, :owner_key, :config_key, :value_text) '
                . $this->dialect()->upsertClause(
                    ['scope', 'owner_key', 'config_key'],
                    ['value_text' => null, 'update_time' => 'CURRENT_TIMESTAMP', 'delete_time' => 'NULL'],
                );
            $this->connection->executeStatement($sql, $this->params($scope, $key) + ['value_text' => $encoded]);
        });
    }

    public function remove(ConfigScope $scope, string $key): void
    {
        $this->connection->transactional(function () use ($scope, $key): void {
            $this->insertEvent($scope, $key, 'remove');
            $sql = 'INSERT INTO sand_system_config_value (scope, owner_key, config_key, value_text, delete_time)'
                . ' VALUES (:scope, :owner_key, :config_key, :value_text, CURRENT_TIMESTAMP) '
                . $this->dialect()->upsertClause(
                    ['scope', 'owner_key', 'config_key'],
                    ['value_text' => null, 'delete_time' => 'CURRENT_TIMESTAMP', 'update_time' => 'CURRENT_TIMESTAMP'],
                );
            $this->connection->executeStatement($sql, $this->params($scope, $key) + ['value_text' => '']);
        });
    }

    public function revision(ConfigScope $scope): int
    {
        $count = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_config_event WHERE scope = :scope AND owner_key = :owner_key',
            ['scope' => $scope->layer, 'owner_key' => $scope->ownerKey],
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    private function insertEvent(ConfigScope $scope, string $key, string $action): void
    {
        $this->connection->executeStatement(
            'INSERT INTO sand_system_config_event (id, scope, owner_key, config_key, action)'
            . ' VALUES (:id, :scope, :owner_key, :config_key, :action)',
            $this->params($scope, $key) + ['id' => $this->ids->next(), 'action' => $action],
        );
    }

    /** @return array{scope: string, owner_key: string, config_key: string} */
    private function params(ConfigScope $scope, string $key): array
    {
        return [
            'scope' => $scope->layer,
            'owner_key' => $scope->ownerKey,
            'config_key' => $key,
        ];
    }

    private function dialect(): SqlDialect
    {
        return $this->dialect ??= SqlDialect::fromConnection($this->connection);
    }
}
