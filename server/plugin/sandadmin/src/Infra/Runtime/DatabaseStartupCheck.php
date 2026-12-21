<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Runtime;

use PDO;
use Sandadmin\Infra\Db\DatabaseSession;
use Sandadmin\Infra\Db\DatabaseSessionGeneration;
use Sandadmin\Infra\Db\DatabaseTransport;
use Sandadmin\Infra\Db\Observation\SqlObserverInterface;
use Sandadmin\Infra\Db\SqlDialect;

final class DatabaseStartupCheck
{
    /**
     * @param array<array-key, mixed> $databaseConfig
     */
    public static function connect(
        array $databaseConfig,
        string $purpose = DatabaseSession::PURPOSE_RUNTIME,
        ?DatabaseSessionGeneration $generation = null,
        ?SqlObserverInterface $sqlObserver = null,
        string $connectionName = 'default',
        bool $requireWritable = true,
    ): PDO {
        $transport = DatabaseTransport::fromConfig($databaseConfig);
        try {
            $pdo = $transport->connect($generation, $sqlObserver, $connectionName);
        } catch (\PDOException $error) {
            throw new \RuntimeException('数据库连接建立失败', 0, $error);
        }
        $mustBePrimary = $requireWritable && $purpose !== DatabaseSession::PURPOSE_REPLICA;
        self::assertEstablished($pdo, $transport, $mustBePrimary);
        DatabaseSession::initialize($pdo, $purpose);

        return $pdo;
    }

    public static function assertEstablished(PDO $pdo, DatabaseTransport $transport, bool $requireWritable = true): void
    {
        SqlDialect::fromPdo($pdo);
        $transport->assertSecureIdentity($pdo);
        if ($requireWritable) {
            $transport->assertPrimaryRole($pdo);
        }
    }

    /**
     * @param array<array-key, mixed> $databaseConfig
     */
    public static function assertConfigured(array $databaseConfig): void
    {
        DatabaseTransport::fromConfig($databaseConfig);
    }
}
