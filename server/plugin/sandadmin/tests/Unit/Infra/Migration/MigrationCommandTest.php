<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Migration\MigrationCommand;
use Sandadmin\Infra\Migration\MigrationConnectionProvider;

/**
 * CLI 参数边界：布尔开关只允许裸 `--adopt-legacy-baseline`，带值形态必须在建连前退出 2。
 */
final class MigrationCommandTest extends TestCase
{
    public function testAdoptLegacyBaselineRejectsExplicitValueBeforeConnection(): void
    {
        $connections = 0;
        $code = MigrationCommand::execute(
            [
                'migrate.php', 'reconcile', '--adopt-legacy-baseline=1',
                '--recovery-point=snap-1', '--evidence=review-1',
            ],
            dirname(__DIR__, 3),
            new class ($connections) implements MigrationConnectionProvider {
                private int $connections;

                public function __construct(int &$connections)
                {
                    $this->connections = &$connections;
                }

                public function connect(string $dsn): Connection
                {
                    ++$this->connections;
                    throw new \LogicException('带值布尔开关不得建连');
                }
            },
            ['APP_ENV' => 'test', 'SAND_TEST_DB_URL' => 'mysql://u:p@127.0.0.1/test'],
        );

        self::assertSame(2, $code);
        self::assertSame(0, $connections);
    }

    public function testNamespaceOptionAcceptedForPluginReconcile(): void
    {
        $method = new \ReflectionMethod(MigrationCommand::class, 'parseOptions');
        $options = $method->invoke(null, [
            '--attempt=' . str_repeat('a', 32),
            '--resolve=abort',
            '--evidence=review-1',
            '--namespace=sand-probe',
            '--connection=sand_probe_mig',
        ], 'reconcile');

        self::assertIsArray($options);
        self::assertSame('sand-probe', $options['namespace'] ?? null);
    }

    public function testConnectionIsClosedWhenCommandFails(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->method('getDatabasePlatform')->willReturn($this->createStub(AbstractPlatform::class));
        $conn->expects(self::once())->method('close');

        $code = MigrationCommand::execute(
            ['migrate.php', 'status', '--dsn=pgsql://u:p@127.0.0.1/test'],
            dirname(__DIR__, 3),
            new class ($conn) implements MigrationConnectionProvider {
                public function __construct(private readonly Connection $conn)
                {
                }

                public function connect(string $dsn): Connection
                {
                    return $this->conn;
                }
            },
            ['APP_ENV' => 'test'],
        );

        self::assertSame(1, $code);
    }
}
