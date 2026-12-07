<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Doctrine\DBAL\Driver\Exception as ExceptionInterface;
use Doctrine\DBAL\Driver\PDO\Exception;
use Doctrine\DBAL\Driver\PDO\Result;
use Doctrine\DBAL\Driver\Result as ResultInterface;
use Doctrine\DBAL\Driver\Statement as StatementInterface;
use Doctrine\DBAL\ParameterType;
use PDO;
use PDOException;
use PDOStatement;

final class ProcessPdoStatement implements StatementInterface
{
    public function __construct(
        private readonly PDOStatement $statement,
        private readonly ProcessDatabase $database,
        private readonly int $generation,
    ) {
        if ($this->statement instanceof SlowQueryPdoStatement) {
            $this->statement->useEntry('dbal_prepared_execute');
        }
    }

    public function bindValue(int|string $param, mixed $value, ParameterType $type): void
    {
        $this->assertCurrentGeneration();
        try {
            $this->statement->bindValue($param, $value, $this->convertParamType($type));
        } catch (PDOException $exception) {
            throw PdoError::note($this->database, $exception);
        }
    }

    /**
     * @internal Driver options can be only specified by a PDO-based driver.
     *
     * @throws ExceptionInterface
     */
    public function bindParamWithDriverOptions(
        string|int $param,
        mixed &$variable,
        ParameterType $type,
        mixed $driverOptions,
    ): void {
        $this->assertCurrentGeneration();
        try {
            $this->statement->bindParam($param, $variable, $this->convertParamType($type), 0, $driverOptions);
        } catch (PDOException $exception) {
            throw PdoError::note($this->database, $exception);
        }
    }

    public function execute(): ResultInterface
    {
        $this->assertCurrentGeneration();
        try {
            $this->statement->execute();
        } catch (PDOException $exception) {
            throw PdoError::note($this->database, $exception);
        }

        return new Result($this->statement);
    }

    private function assertCurrentGeneration(): void
    {
        if ($this->generation === $this->database->generation()) {
            return;
        }

        $error = new PDOException('数据库物理会话已更替，预编译语句已作废');
        $error->errorInfo = ['HY000', 0, 'stale prepared statement'];
        throw Exception::new($error);
    }

    /**
     * @phpstan-return PDO::PARAM_*
     */
    private function convertParamType(ParameterType $type): int
    {
        return match ($type) {
            ParameterType::NULL => PDO::PARAM_NULL,
            ParameterType::INTEGER => PDO::PARAM_INT,
            ParameterType::STRING,
            ParameterType::ASCII => PDO::PARAM_STR,
            ParameterType::BINARY,
            ParameterType::LARGE_OBJECT => PDO::PARAM_LOB,
            ParameterType::BOOLEAN => PDO::PARAM_BOOL,
        };
    }
}
