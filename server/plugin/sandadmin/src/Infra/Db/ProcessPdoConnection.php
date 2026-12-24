<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Doctrine\DBAL\Driver\Connection as ConnectionInterface;
use Doctrine\DBAL\Driver\PDO\Exception;
use Doctrine\DBAL\Driver\Result as ResultInterface;
use Doctrine\DBAL\Driver\Statement as StatementInterface;
use Sandadmin\Infra\Db\Observation\ObservingPdoStatement;

/**
 * DBAL 驱动连接代理：每次调用经 ProcessDatabase 取当前 PDO。
 * 这样进程重连后 DBAL 包装对象不必废弃，物理连接也不会按请求重复新建。
 */
final class ProcessPdoConnection implements ConnectionInterface
{
    public function __construct(private readonly ProcessDatabase $database)
    {
    }

    public function prepare(string $sql): StatementInterface
    {
        try {
            $statement = $this->database->pdo()->prepare($sql);
            if ($statement instanceof ObservingPdoStatement || $statement instanceof SlowPdoStatement) {
                $statement->suppressObservation();
            }
            if (!$statement instanceof \PDOStatement) {
                throw new \PDOException('数据库预处理失败');
            }

            return new ProcessPdoStatement(
                $this->database->leaseStatement($statement),
                $this->database,
                $this->database->generation(),
            );
        } catch (\PDOException $error) {
            throw $this->convert($error);
        }
    }

    public function query(string $sql): ResultInterface
    {
        $started = microtime(true);
        try {
            $statement = DatabaseControl::query($this->database->pdo(), $sql);
            if (!$statement instanceof \PDOStatement) {
                throw new \PDOException('数据库查询失败');
            }

            return new ProcessPdoResult($this->database->leaseStatement($statement));
        } catch (\PDOException $error) {
            throw $this->convert($error);
        } finally {
            $this->database->noteQuery(microtime(true) - $started);
        }
    }

    public function quote(string $value): string
    {
        try {
            $quoted = $this->database->pdo()->quote($value);
            if (!is_string($quoted)) {
                throw new \PDOException('数据库引号转义失败');
            }

            return $quoted;
        } catch (\PDOException $error) {
            throw $this->convert($error);
        }
    }

    public function exec(string $sql): int
    {
        $started = microtime(true);
        try {
            $result = DatabaseControl::exec($this->database->pdo(), $sql);
            if ($result === false) {
                throw new \PDOException('数据库执行失败');
            }

            return $result;
        } catch (\PDOException $error) {
            throw $this->convert($error);
        } finally {
            $this->database->noteQuery(microtime(true) - $started);
        }
    }

    public function lastInsertId(): string
    {
        try {
            $id = $this->database->pdo()->lastInsertId();
            if (!is_string($id) || $id === '') {
                throw new \PDOException('数据库无法返回自增标识');
            }

            return $id;
        } catch (\PDOException $error) {
            throw $this->convert($error);
        }
    }

    public function beginTransaction(): void
    {
        try {
            if (!$this->database->pdo()->beginTransaction()) {
                throw new \PDOException('数据库事务开启失败');
            }
        } catch (\PDOException $error) {
            throw $this->convert($error);
        }
    }

    public function commit(): void
    {
        try {
            if (!$this->database->pdo()->commit()) {
                throw new \PDOException('数据库事务提交失败');
            }
        } catch (\PDOException $error) {
            throw $this->convert($error);
        }
    }

    public function rollBack(): void
    {
        try {
            if (!$this->database->pdo()->rollBack()) {
                throw new \PDOException('数据库事务回滚失败');
            }
        } catch (\PDOException $error) {
            throw $this->convert($error);
        }
    }

    public function getNativeConnection(): \PDO
    {
        return $this->database->nativePdo();
    }

    public function getServerVersion(): string
    {
        try {
            $version = $this->database->pdo()->getAttribute(\PDO::ATTR_SERVER_VERSION);

            return is_string($version) ? $version : '';
        } catch (\PDOException $error) {
            throw $this->convert($error);
        }
    }

    private function convert(\PDOException $error): Exception
    {
        $this->database->noteException($error);

        return Exception::new($error);
    }
}
