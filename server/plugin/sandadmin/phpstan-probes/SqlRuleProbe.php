<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\PHPStan\Probe;

/** SQL 静态门禁判红探针；只供单独 analyse app/phpstan，不进正常 paths。 */
final class SqlRuleProbe
{
    public function raw(\PDO $pdo, string $table): void
    {
        $sql = 'SELECT id FROM ' . $table;
        $pdo->query($sql);
    }

    public function ddl(): string
    {
        return 'CREATE TABLE sand_tool_probe (id bigint NOT NULL)';
    }

    public function selectAll(): string
    {
        return 'SELECT * FROM sand_system_user';
    }
}
