<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use PDO;
use PDOStatement;

final class FakePdoStatement extends PDOStatement
{
    /** @var array<string, scalar|null>|null */
    public ?array $params = null;

    /** @var array<string, mixed>|false */
    private readonly array|false $row;

    /** @param array<string, mixed>|false $row */
    public function __construct(array|false $row)
    {
        $this->row = $row;
    }

    /** @param array<string, scalar|null>|null $params */
    public function execute(?array $params = null): bool
    {
        $this->params = $params;

        return true;
    }

    public function fetch(
        int $mode = PDO::FETCH_DEFAULT,
        int $cursorOrientation = PDO::FETCH_ORI_NEXT,
        int $cursorOffset = 0,
    ): mixed {
        return $this->row;
    }
}
