<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Doctrine\DBAL\Driver\PDO\Exception;
use Doctrine\DBAL\Driver\Result as ResultInterface;
use Doctrine\DBAL\Exception\InvalidColumnIndex;
use PDO;
use PDOException;
use ValueError;

/** 进程连接的结果集：经租约访问裸语句，物理会话更替后读取明确失败而不是继续消费旧会话。 */
final class ProcessPdoResult implements ResultInterface
{
    public function __construct(private readonly PdoStatementLease $lease)
    {
    }

    /** @return list<mixed>|false */
    public function fetchNumeric(): array|false
    {
        /** @var list<mixed>|false $row */
        $row = $this->fetch(PDO::FETCH_NUM);

        return $row;
    }

    /** @return array<string, mixed>|false */
    public function fetchAssociative(): array|false
    {
        /** @var array<string, mixed>|false $row */
        $row = $this->fetch(PDO::FETCH_ASSOC);

        return $row;
    }

    public function fetchOne(): mixed
    {
        return $this->fetch(PDO::FETCH_COLUMN);
    }

    /** @return list<list<mixed>> */
    public function fetchAllNumeric(): array
    {
        /** @var list<list<mixed>> $rows */
        $rows = $this->fetchAll(PDO::FETCH_NUM);

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public function fetchAllAssociative(): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /** @return list<mixed> */
    public function fetchFirstColumn(): array
    {
        /** @var list<mixed> $rows */
        $rows = $this->fetchAll(PDO::FETCH_COLUMN);

        return $rows;
    }

    public function rowCount(): int
    {
        try {
            return $this->statement()->rowCount();
        } catch (PDOException $exception) {
            throw $this->convert($exception);
        }
    }

    public function columnCount(): int
    {
        try {
            return $this->statement()->columnCount();
        } catch (PDOException $exception) {
            throw $this->convert($exception);
        }
    }

    /** @throws Exception */
    public function getColumnName(int $index): string
    {
        try {
            $meta = $this->statement()->getColumnMeta($index);
        } catch (ValueError $exception) {
            throw InvalidColumnIndex::new($index, $exception);
        } catch (PDOException $exception) {
            throw $this->convert($exception);
        }
        if ($meta === false) {
            throw InvalidColumnIndex::new($index);
        }

        return $meta['name'];
    }

    /** 结果集收尾只关游标，不持有语句所有权；物理会话作废由租约统一承担。 */
    public function free(): void
    {
        try {
            $statement = $this->lease->statement();
        } catch (PDOException) {
            return;
        }
        $statement->closeCursor();
    }

    /** @throws Exception */
    private function statement(): \PDOStatement
    {
        try {
            return $this->lease->statement();
        } catch (PDOException $exception) {
            throw $this->convert($exception);
        }
    }

    /**
     * @phpstan-param PDO::FETCH_* $mode
     *
     * @throws Exception
     */
    private function fetch(int $mode): mixed
    {
        try {
            return $this->statement()->fetch($mode);
        } catch (PDOException $exception) {
            throw $this->convert($exception);
        }
    }

    /**
     * @phpstan-param PDO::FETCH_* $mode
     *
     * @return list<mixed>
     *
     * @throws Exception
     */
    private function fetchAll(int $mode): array
    {
        try {
            return array_values($this->statement()->fetchAll($mode));
        } catch (PDOException $exception) {
            throw $this->convert($exception);
        }
    }

    private function convert(PDOException $exception): Exception
    {
        return Exception::new($exception);
    }
}
