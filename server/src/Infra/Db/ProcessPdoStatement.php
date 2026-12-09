<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Doctrine\DBAL\Driver\PDO\Statement;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement as StatementInterface;
use Doctrine\DBAL\ParameterType;

/** DBAL 预处理执行计时包装：只把耗时与驱动送进指标，SQL、参数和结果集不进本对象。 */
final class ProcessPdoStatement implements StatementInterface
{
    public function __construct(
        private readonly Statement $inner,
        private readonly ProcessDatabase $database,
    ) {
    }

    public function bindValue(int|string $param, mixed $value, ParameterType $type): void
    {
        $this->inner->bindValue($param, $value, $type);
    }

    public function execute(): Result
    {
        $started = microtime(true);
        try {
            return $this->inner->execute();
        } catch (\Doctrine\DBAL\Driver\Exception $error) {
            $previous = $error->getPrevious();
            if ($previous instanceof \PDOException) {
                $this->database->noteException($previous);
            }
            throw $error;
        } finally {
            $this->database->noteQuery(microtime(true) - $started);
        }
    }
}
