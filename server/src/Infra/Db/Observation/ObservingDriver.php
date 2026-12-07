<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Observation;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Sandadmin\Infra\Log\RequestScope;

/**
 * DBAL 驱动观测接缝：每次物理/代理连接建立后包上一层，不替换重连语义。
 *
 * @phpstan-import-type Params from DriverManager
 */
final class ObservingDriver extends AbstractDriverMiddleware
{
    public function __construct(
        Driver $driver,
        private readonly SqlObserverInterface $observer,
        private readonly string $connectionName,
        private readonly RequestScope $scope,
    ) {
        parent::__construct($driver);
    }

    /**
     * @phpstan-param Params $params
     */
    public function connect(
        #[\SensitiveParameter]
        array $params,
    ): DriverConnection {
        return new ObservingConnection(parent::connect($params), $this->observer, $this->connectionName, $this->scope);
    }
}
