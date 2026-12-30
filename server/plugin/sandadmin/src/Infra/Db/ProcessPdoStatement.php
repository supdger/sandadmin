<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Doctrine\DBAL\Driver\PDO\Exception;
use Doctrine\DBAL\Driver\Result as ResultInterface;
use Doctrine\DBAL\Driver\Statement as StatementInterface;
use Doctrine\DBAL\ParameterType;
use PDO;
use PDOException;
use PDOStatement;

/** 进程连接的预编译语句：经租约访问裸语句，物理会话更替后执行明确失败。 */
final class ProcessPdoStatement implements StatementInterface
{
    public function __construct(
        private readonly PdoStatementLease $lease,
        private readonly ProcessDatabase $database,
        private readonly int $generation,
    ) {
        $statement = $this->lease->statement();
        if ($statement instanceof SlowPdoStatement) {
            $statement->useEntry('dbal_prepared_execute');
        }
    }

    public function bindValue(int|string $param, mixed $value, ParameterType $type): void
    {
        $statement = $this->statement();
        try {
            $statement->bindValue($param, $value, $this->convertParamType($type));
        } catch (PDOException $exception) {
            throw PdoError::note($this->database, $exception);
        }
    }

    public function execute(): ResultInterface
    {
        $statement = $this->statement();
        $started = microtime(true);
        try {
            $statement->execute();
        } catch (PDOException $exception) {
            throw PdoError::note($this->database, $exception);
        } finally {
            $this->database->noteQuery(microtime(true) - $started);
        }

        return new ProcessPdoResult($this->lease);
    }

    /** @throws Exception */
    private function statement(): PDOStatement
    {
        $this->assertCurrentGeneration();
        try {
            return $this->lease->statement();
        } catch (PDOException $exception) {
            throw Exception::new($exception);
        }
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
