<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Doctrine\DBAL\Driver\PDO\Exception;
use Doctrine\DBAL\Driver\PDO\Statement;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\ParameterType;

/** 物理代次敏感的预编译语句；连接重建后旧语句必须失败，不得沿旧 TCP 会话执行。 */
final class ProcessPdoStatement implements \Doctrine\DBAL\Driver\Statement
{
    public function __construct(
        private readonly Statement $inner,
        private readonly ProcessDatabase $database,
        private readonly int $generation,
    ) {
    }

    public function bindValue(int|string $param, mixed $value, ParameterType $type): void
    {
        $this->assertCurrent();
        $this->inner->bindValue($param, $value, $type);
    }

    public function execute(): Result
    {
        $this->assertCurrent();

        return $this->inner->execute();
    }

    private function assertCurrent(): void
    {
        if ($this->database->physicalGeneration() === $this->generation) {
            return;
        }
        $error = new \PDOException('数据库物理连接已重建，旧预编译语句作废');
        $this->database->noteException($error);

        throw Exception::new($error);
    }
}
