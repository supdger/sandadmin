<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use PDO;
use PDOStatement;

final class FakePdo extends PDO
{
    /** @var list<string> */
    public array $queries = [];

    /** @var list<FakePdoStatement> */
    public array $statements = [];

    /** @var list<array<string, mixed>|false> */
    public array $rows = [];

    public string|false $insertId = '0';

    public function __construct(
        private readonly string $driverName = 'mysql',
        private readonly string $serverVersion = '8.4.0',
    ) {
    }

    public function getAttribute(int $attribute): mixed
    {
        return match ($attribute) {
            PDO::ATTR_DRIVER_NAME => $this->driverName,
            PDO::ATTR_SERVER_VERSION => $this->serverVersion,
            default => null,
        };
    }

    /** @param array<array-key, mixed> $options */
    public function prepare(string $query, array $options = []): PDOStatement
    {
        $this->queries[] = $query;
        $row = $this->rows[0] ?? false;
        if ($this->rows !== []) {
            array_shift($this->rows);
        }
        $statement = new FakePdoStatement($row);
        $this->statements[] = $statement;

        return $statement;
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return $this->insertId;
    }
}
