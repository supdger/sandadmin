<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Iterator;
use PDO;
use PDOStatement;

/** 原生 PDO 门面返回的语句代理：只持有可作废租约，不把底层物理会话钉在内存里。 */
final class LeasedPdoStatement extends PDOStatement
{
    public function __construct(private readonly PdoStatementLease $lease)
    {
        $this->queryString = $lease->statement()->queryString;
    }

    public function bindColumn(string|int $column, mixed &$var, int $type = PDO::PARAM_STR, int $maxLength = 0, mixed $driverOptions = null): bool
    {
        return $this->statement()->bindColumn($column, $var, $type, $maxLength, $driverOptions);
    }

    public function bindParam(string|int $param, mixed &$var, int $type = PDO::PARAM_STR, int $maxLength = 0, mixed $driverOptions = null): bool
    {
        return $this->statement()->bindParam($param, $var, $type, $maxLength, $driverOptions);
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        return $this->statement()->bindValue($param, $value, $type);
    }

    public function closeCursor(): bool
    {
        return $this->statement()->closeCursor();
    }

    public function columnCount(): int
    {
        return $this->statement()->columnCount();
    }

    public function debugDumpParams(): ?bool
    {
        return $this->statement()->debugDumpParams();
    }

    public function errorCode(): ?string
    {
        return $this->statement()->errorCode();
    }

    /** @return array<array-key, mixed> */
    public function errorInfo(): array
    {
        return $this->statement()->errorInfo();
    }

    /** @param array<array-key, mixed>|null $params */
    public function execute(?array $params = null): bool
    {
        return $this->statement()->execute($params);
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->statement()->fetch($mode, $cursorOrientation, $cursorOffset);
    }

    /** @return array<array-key, mixed> */
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->statement()->fetchAll($mode, ...$args);
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->statement()->fetchColumn($column);
    }

    /** @param array<array-key, mixed> $constructorArgs */
    public function fetchObject(?string $class = 'stdClass', array $constructorArgs = []): object|false
    {
        $class ??= 'stdClass';
        if (!class_exists($class)) {
            throw new \TypeError('PDOStatement::fetchObject(): Argument #1 ($class) must be a valid class name, ' . $class . ' given');
        }

        return $this->statement()->fetchObject($class, $constructorArgs);
    }

    public function getAttribute(int $name): mixed
    {
        return $this->statement()->getAttribute($name);
    }

    /** @return array<string, mixed>|false */
    public function getColumnMeta(int $column): array|false
    {
        return $this->statement()->getColumnMeta($column);
    }

    public function nextRowset(): bool
    {
        return $this->statement()->nextRowset();
    }

    public function rowCount(): int
    {
        return $this->statement()->rowCount();
    }

    public function setAttribute(int $attribute, mixed $value): bool
    {
        return $this->statement()->setAttribute($attribute, $value);
    }

    public function setFetchMode(int $mode, mixed ...$args): true
    {
        $result = $this->statement()->setFetchMode($mode, ...$args);
        if ($result !== true) {
            throw new \PDOException('数据库语句读取模式设置失败');
        }

        return true;
    }

    /** @return Iterator<int, mixed> */
    public function getIterator(): Iterator
    {
        // 先校验租约有效，不把裸 PDOStatement 交给原生迭代器，避免外部持有迭代器时钉死底层会话。
        $this->statement();

        return $this->iterate();
    }

    /** @return \Generator<int, mixed, mixed, void> */
    private function iterate(): \Generator
    {
        $index = 0;
        while (($row = $this->statement()->fetch()) !== false) {
            yield $index => $row;
            $index++;
        }
    }

    private function statement(): PDOStatement
    {
        return $this->lease->statement();
    }
}
