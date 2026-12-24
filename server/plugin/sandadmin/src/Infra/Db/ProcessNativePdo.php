<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use PDO;
use PDOException;
use PDOStatement;

/**
 * 原生 PDO 门面：每次调用按代次转交当前物理会话，自身不持有底层 PDO。
 * 会话换代后门面与由它派生的语句一并失效，外部长期持有也不能阻止物理释放。
 */
final class ProcessNativePdo extends PDO
{
    public function __construct(
        private readonly ProcessDatabase $database,
        private readonly int $generation,
    ) {
    }

    public function beginTransaction(): bool
    {
        return $this->pdo()->beginTransaction();
    }

    public function commit(): bool
    {
        return $this->pdo()->commit();
    }

    public function errorCode(): ?string
    {
        return $this->pdo()->errorCode();
    }

    /** @return array<array-key, mixed> */
    public function errorInfo(): array
    {
        return $this->pdo()->errorInfo();
    }

    public function exec(string $statement): int|false
    {
        return $this->pdo()->exec($statement);
    }

    public function getAttribute(int $attribute): mixed
    {
        return $this->pdo()->getAttribute($attribute);
    }

    public function inTransaction(): bool
    {
        return $this->pdo()->inTransaction();
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return $this->pdo()->lastInsertId($name);
    }

    /** @param array<int|string, mixed> $options */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $statement = $this->pdo()->prepare($query, $options);
        if (!$statement instanceof PDOStatement) {
            return false;
        }

        return new LeasedPdoStatement($this->database->leaseStatement($statement));
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $pdo = $this->pdo();
        $statement = $fetchMode === null
            ? $pdo->query($query)
            : $pdo->query($query, $fetchMode, ...$fetchModeArgs);
        if (!$statement instanceof PDOStatement) {
            return false;
        }

        return new LeasedPdoStatement($this->database->leaseStatement($statement));
    }

    public function quote(string $string, int $type = PDO::PARAM_STR): string|false
    {
        return $this->pdo()->quote($string, $type);
    }

    public function rollBack(): bool
    {
        return $this->pdo()->rollBack();
    }

    public function setAttribute(int $attribute, mixed $value): bool
    {
        return $this->pdo()->setAttribute($attribute, $value);
    }

    private function pdo(): PDO
    {
        if ($this->generation !== $this->database->generation()) {
            $error = new PDOException('数据库物理会话已更替，原生连接门面已作废');
            $error->errorInfo = ['HY000', 0, 'stale native connection'];
            throw $error;
        }

        return $this->database->pdo();
    }
}
