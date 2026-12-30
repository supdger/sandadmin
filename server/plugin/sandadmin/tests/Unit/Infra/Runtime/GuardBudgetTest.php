<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Runtime;

use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use Sandadmin\Bootstrap\RuntimeConfigGuard;
use Sandadmin\Infra\Db\ConnectionBudgetException;
use Sandadmin\Tests\Support\ManualTicker;

/** 连接预算超红线是确定性配置失败：必须走主进程拒启，而不是杀 worker 让 master 反复 fork。 */
final class GuardBudgetTest extends TestCase
{
    public function testBudgetFailureHaltsMasterAndRethrows(): void
    {
        $worker = new \stdClass();
        $halted = [];
        $halt = static function (object $target) use (&$halted): void {
            $halted[] = $target;
        };
        $handshake = static function (): void {
            throw new ConnectionBudgetException('数据库连接预算超红线：需要 16，安全上限 3');
        };

        try {
            RuntimeConfigGuard::start($worker, self::config(), new ManualTicker(), $halt, $handshake);
            self::fail('预算失败必须向上抛出');
        } catch (ConnectionBudgetException) {
        }
        self::assertSame([$worker], $halted, '确定性预算失败必须停主进程拒启');
    }

    public function testHealthyHandshakeDoesNotHalt(): void
    {
        $halted = [];
        $halt = static function (object $target) use (&$halted): void {
            $halted[] = $target;
        };
        $handshake = static function (): void {
        };

        RuntimeConfigGuard::start(new \stdClass(), self::config(), new ManualTicker(), $halt, $handshake);

        self::assertSame([], $halted);
    }

    public function testUnexpectedHandshakeErrorDoesNotHalt(): void
    {
        $halted = [];
        $halt = static function (object $target) use (&$halted): void {
            $halted[] = $target;
        };
        $handshake = static function (): void {
            throw new \RuntimeException('未分类失败');
        };

        try {
            RuntimeConfigGuard::start(new \stdClass(), self::config(), new ManualTicker(), $halt, $handshake);
            self::fail('非预算类失败按原路径向上抛出');
        } catch (\RuntimeException $error) {
            self::assertNotInstanceOf(ConnectionBudgetException::class, $error);
        }
        self::assertSame([], $halted, '非确定性失败不许误停主进程');
    }

    public function testBudgetAssertionThrowsDedicatedTypeWhenOverLine(): void
    {
        $method = new \ReflectionMethod(RuntimeConfigGuard::class, 'assertConnectionBudget');

        try {
            $method->invoke(null, new BudgetProbePdo('5'), 4);
            self::fail('超红线必须抛出专用异常');
        } catch (ConnectionBudgetException $error) {
            self::assertStringContainsString('超红线', $error->getMessage());
        }
    }

    public function testBudgetAssertionPassesWithinLimit(): void
    {
        $method = new \ReflectionMethod(RuntimeConfigGuard::class, 'assertConnectionBudget');
        $method->invoke(null, new BudgetProbePdo('1000'), 4);
        $this->addToAssertionCount(1);
    }

    /** @return array<string, mixed> */
    private static function config(): array
    {
        return [
            'database' => [
                'default' => 'pgsql',
                'connections' => [
                    'pgsql' => [
                        'driver' => 'pgsql',
                        'host' => '127.0.0.1',
                        'port' => 1,
                        'database' => 'app',
                        'username' => 'user',
                        'password' => 'pass',
                        'connect_timeout' => 1,
                        'charset' => 'utf8',
                        'app_env' => 'test',
                        'connection_mode' => 'direct',
                    ],
                ],
            ],
        ];
    }
}

/** 预算核验探针：上报 MySQL 身份，max_connections 查询返回编排好的值。 */
final class BudgetProbePdo extends PDO
{
    public function __construct(private readonly string $maxConnections)
    {
    }

    public function getAttribute(int $attribute): mixed
    {
        return $attribute === PDO::ATTR_DRIVER_NAME ? 'mysql' : null;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement
    {
        return new BudgetProbeStatement($this->maxConnections);
    }
}

final class BudgetProbeStatement extends PDOStatement
{
    public function __construct(private readonly string $value)
    {
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->value;
    }
}
