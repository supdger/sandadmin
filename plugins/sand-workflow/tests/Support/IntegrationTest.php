<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use SandWorkflow\Infra\SnowflakeGenerator;
use SandWorkflow\Infra\SystemClock;
use SandWorkflow\Infra\WorkflowStore;
use SandWorkflow\Service\WorkflowEngine;

abstract class IntegrationTest extends TestCase
{
    protected function connect(string $driver): Connection
    {
        if ($driver === 'pgsql') {
            return DriverManager::getConnection([
                'driver' => 'pdo_pgsql',
                'host' => getenv('SAND_WORKFLOW_PG_HOST') ?: '127.0.0.1',
                'port' => (int) (getenv('SAND_WORKFLOW_PG_PORT') ?: 15432),
                'dbname' => getenv('SAND_WORKFLOW_PG_DB') ?: 'sandwf',
                'user' => getenv('SAND_WORKFLOW_PG_USER') ?: 'postgres',
                'password' => getenv('SAND_WORKFLOW_PG_PASSWORD') ?: 'postgres',
            ]);
        }

        return DriverManager::getConnection([
            'driver' => 'pdo_mysql',
            'host' => getenv('SAND_WORKFLOW_MYSQL_HOST') ?: '127.0.0.1',
            'port' => (int) (getenv('SAND_WORKFLOW_MYSQL_PORT') ?: 13306),
            'dbname' => getenv('SAND_WORKFLOW_MYSQL_DB') ?: 'sandwf',
            'user' => getenv('SAND_WORKFLOW_MYSQL_USER') ?: 'root',
            'password' => getenv('SAND_WORKFLOW_MYSQL_PASSWORD') ?: 'root',
            'charset' => 'utf8mb4',
        ]);
    }

    /** @return array{0: Connection, 1: WorkflowEngine} */
    protected function engine(string $driver, ?Connection $connection = null, ?int $nodeId = null): array
    {
        $useConnection = $connection ?? $this->connect($driver);
        $store = new WorkflowStore($useConnection);
        $ids = new SnowflakeGenerator($nodeId ?? random_int(1, 8191));

        return [$useConnection, new WorkflowEngine($useConnection, $store, $ids, new SystemClock())];
    }

    protected function migrate(Connection $connection, string $driver, string $direction): void
    {
        $dir = dirname(__DIR__, 2) . '/migrations/' . $driver;
        $files = [];
        foreach (glob($dir . '/*.sql') ?: [] as $file) {
            $isDown = str_ends_with($file, '.down.sql');
            if (($direction === 'up' && !$isDown) || ($direction === 'down' && $isDown)) {
                $files[] = $file;
            }
        }
        sort($files, SORT_STRING);
        if ($direction === 'down') {
            $files = array_reverse($files);
        }
        foreach ($files as $file) {
            $this->runFile($connection, $file);
        }
    }

    protected function resetDatabase(Connection $connection, string $driver): void
    {
        $this->migrate($connection, $driver, 'down');
        $this->migrate($connection, $driver, 'up');
    }

    /** @return list<string> */
    protected function tableNames(Connection $connection, string $driver): array
    {
        if ($driver === 'pgsql') {
            $rows = $connection->fetchFirstColumn(
                "SELECT tablename FROM pg_catalog.pg_tables WHERE schemaname = 'public' AND tablename LIKE 'sand_workflow_%' ORDER BY tablename",
            );
        } else {
            $rows = $connection->fetchFirstColumn(
                "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'sand_workflow_%' ORDER BY table_name",
            );
        }

        return array_values(array_map('strval', $rows));
    }

    /** @return array<string, mixed> */
    protected function simpleFlow(string $mode = 'any', array $assignees = [11], ?array $timeout = null): array
    {
        $approve = [
            'id' => 'manager',
            'type' => 'approve',
            'name' => '经理审批',
            'assignees' => $assignees,
            'mode' => $mode,
            'next' => 'finish',
        ];
        if ($timeout !== null) {
            $approve['timeout'] = $timeout;
        }

        return [
            'version' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'start', 'name' => '开始', 'next' => 'manager'],
                $approve,
                ['id' => 'finish', 'type' => 'end', 'name' => '结束'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    protected function twoStepFlow(): array
    {
        return [
            'version' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'start', 'name' => '开始', 'next' => 'first'],
                ['id' => 'first', 'type' => 'approve', 'name' => '一审', 'assignees' => [11], 'mode' => 'any', 'next' => 'second'],
                ['id' => 'second', 'type' => 'approve', 'name' => '二审', 'assignees' => [12], 'mode' => 'any', 'next' => 'finish'],
                ['id' => 'finish', 'type' => 'end', 'name' => '结束'],
            ],
        ];
    }

    protected function publish(WorkflowEngine $engine, array $flow, string $code = 'leave'): array
    {
        return $engine->publishDefinition(10, $code, '请假流程', null, $flow, 99, 'publish-' . $code . '-' . bin2hex(random_bytes(4)));
    }

    /** @return array<string, mixed> */
    protected function start(WorkflowEngine $engine, int $definitionId, array $variables = []): array
    {
        return $engine->startInstance(
            10,
            $definitionId,
            null,
            $variables,
            '请假审批',
            'leave',
            'biz-1',
            100,
            'start-' . bin2hex(random_bytes(5)),
        );
    }

    private function runFile(Connection $connection, string $file): void
    {
        $text = file_get_contents($file);
        if (!is_string($text)) {
            throw new \RuntimeException('迁移文件不可读：' . $file);
        }
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            if (!str_starts_with(trim($line), '--')) {
                $lines[] = $line;
            }
        }
        foreach (explode(';', implode("\n", $lines)) as $statement) {
            $sql = trim($statement);
            if ($sql !== '') {
                $connection->executeStatement($sql);
            }
        }
    }
}
