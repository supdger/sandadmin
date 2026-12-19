<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use SandWorkflow\Tests\Support\IntegrationTest;

final class MigrationTest extends IntegrationTest
{
    /** @return list<list<string>> */
    public static function drivers(): array
    {
        return [['pgsql'], ['mysql']];
    }

    #[DataProvider('drivers')]
    public function testUpgradeDowngradeAndUpgradeAgain(string $driver): void
    {
        $connection = $this->connect($driver);
        $this->migrate($connection, $driver, 'up');
        self::assertSame([
            'sand_workflow_copy',
            'sand_workflow_definition',
            'sand_workflow_instance',
            'sand_workflow_outbox',
            'sand_workflow_record',
            'sand_workflow_task',
            'sand_workflow_token',
            'sand_workflow_version',
        ], $this->tableNames($connection, $driver));

        $this->migrate($connection, $driver, 'down');
        self::assertSame([], $this->tableNames($connection, $driver));

        $this->migrate($connection, $driver, 'up');
        self::assertCount(8, $this->tableNames($connection, $driver));
    }
}
