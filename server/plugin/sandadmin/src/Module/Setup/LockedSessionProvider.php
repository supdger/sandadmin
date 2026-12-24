<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Setup;

use Doctrine\DBAL\Connection;
use PDO;
use Sandadmin\Infra\Db\DatabaseSession;
use Sandadmin\Infra\Db\DatabaseTransport;
use Sandadmin\Infra\Migration\DbalMigrationConnectionProvider;
use Sandadmin\Infra\Migration\MigrationConnectionProvider;
use Sandadmin\Infra\Runtime\DatabaseStartupCheck;

/**
 * 让迁移和建管理员复用持有初始化锁的那条物理会话：
 * 会话一断，锁与写入能力同时失效，不存在换一条新连接继续写的路径。
 */
final class LockedSessionProvider implements MigrationConnectionProvider
{
    public function __construct(private readonly PDO $session)
    {
    }

    public function connect(string $dsn): Connection
    {
        $session = $this->session;

        return (new DbalMigrationConnectionProvider(
            /** @param array<array-key, mixed> $config */
            static function (array $config, string $purpose) use ($session): PDO {
                DatabaseStartupCheck::assertEstablished($session, DatabaseTransport::fromConfig($config));
                DatabaseSession::initialize($session, $purpose);

                return $session;
            },
        ))->connect($dsn);
    }
}
