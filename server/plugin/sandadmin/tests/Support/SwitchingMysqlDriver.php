<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Doctrine\DBAL\Driver\AbstractMySQLDriver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver as PdoMysqlDriver;

/** 测试驱动：模拟代理或接入层在重连后把同一连接参数路由到另一套 MySQL 账本。 */
final class SwitchingMysqlDriver extends AbstractMySQLDriver
{
    private ?string $shadowDatabase = null;

    private bool $useShadow = false;

    private readonly PdoMysqlDriver $inner;

    public function __construct()
    {
        $this->inner = new PdoMysqlDriver();
    }

    public function connect(
        #[\SensitiveParameter]
        array $params,
    ): DriverConnection {
        if ($this->useShadow && $this->shadowDatabase !== null) {
            $params['dbname'] = $this->shadowDatabase;
        }

        return $this->inner->connect($params);
    }

    public function shadowDatabase(string $database): void
    {
        $this->shadowDatabase = $database;
    }

    public function useShadow(bool $use): void
    {
        $this->useShadow = $use;
    }
}
