<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Ai;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Ai\AiException;
use Sandadmin\Domain\Ai\AiOperation;
use Sandadmin\Domain\Ai\AiToolEvent;
use Sandadmin\Domain\Ai\AiToolTier;
use Sandadmin\Domain\Ai\AiUsage;
use Sandadmin\Domain\Ai\AiUsageRecord;
use Sandadmin\Infra\Ai\DatabaseConfirmationStore;
use Sandadmin\Infra\Ai\DatabaseOrgStore;
use Sandadmin\Infra\Ai\DatabaseQuotaStore;
use Sandadmin\Infra\Ai\DatabaseToolAudit;
use Sandadmin\Infra\Ai\DatabaseUsageRecorder;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Tests\Support\Ai\FixedIdIssuer;
use Sandadmin\Tests\Support\FixedClock;

/** 候选表的真实库验证；测试自行建临时表并在收尾删除，不执行仓库迁移。 */
final class DatabaseAiStoreTest extends TestCase
{
    private const TABLES = [
        'sand_ai_usage',
        'sand_ai_tool_audit',
        'sand_ai_confirmation',
        'sand_ai_org_config',
        'sand_ai_quota',
        'sand_ai_quota_lease',
    ];

    public function testStoresWorkOnRealDatabase(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            throw new \RuntimeException('integration 套件必须有 SAND_TEST_DB_URL');
        }
        $conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        try {
            $this->createTables($conn);
            $clock = new FixedClock();
            $ids = new FixedIdIssuer(1000);
            $usage = new DatabaseUsageRecorder($conn, $ids, $clock);
            $audit = new DatabaseToolAudit($conn, $ids, $clock);
            $confirmations = new DatabaseConfirmationStore($conn, $ids, $clock);
            $quota = new DatabaseQuotaStore($conn, $ids, $clock);
            $orgs = new DatabaseOrgStore($conn);
            $this->seedOrgs($conn);

            $config = $orgs->get(1);
            self::assertNotNull($config);
            self::assertSame(100, $config->periodTokenQuota);
            self::assertSame('USD', $config->costCurrency);
            self::assertNull($orgs->get(99));

            $usage->record(new AiUsageRecord(
                1,
                'answer',
                AiOperation::Chat,
                'primary',
                'model-a',
                new AiUsage(10, 5, 15),
                12,
                true,
                null,
                'req-db-ai',
            ));
            self::assertSame(15, $this->intValue($conn->fetchOne('SELECT cost_micros FROM sand_ai_usage')));

            $audit->record(new AiToolEvent(1, 7, 'req-db-tool', 'danger', AiToolTier::HighRisk, 'rejected', 'AI_CONFIRMATION_REQUIRED', str_repeat('a', 64), str_repeat('b', 64), 3));
            self::assertSame(str_repeat('a', 64), $conn->fetchOne('SELECT input_digest FROM sand_ai_tool_audit'));

            $now = $clock->now()->getTimestamp();
            $nonce = hash('sha256', 'nonce-db-ai');
            $confirmations->put($nonce, $now + 100);
            self::assertTrue($confirmations->consume($nonce, $now));
            self::assertFalse($confirmations->consume($nonce, $now));

            $lease = $quota->reserve(1, '2026-11', 60, 60, 100, 100);
            try {
                $quota->reserve(1, '2026-11', 41, 0, 100, 100);
                self::fail('预留合计超过配额时应失败');
            } catch (AiException $error) {
                self::assertSame('AI_QUOTA_EXCEEDED', $error->errorCode());
            }
            $quota->settle($lease, 35, 30);
            $second = $quota->reserve(1, '2026-11', 65, 70, 100, 100);
            $quota->release($second);
            $third = $quota->reserve(1, '2026-11', 65, 70, 100, 100);
            $quota->release($third);
            $other = $quota->reserve(2, '2026-11', 100, 100, 100, 100);
            $quota->release($other);

            self::assertSame(35, $this->intValue($conn->fetchOne(
                'SELECT used_tokens FROM sand_ai_quota WHERE org_id = 1 AND period_month = :period',
                ['period' => '2026-11'],
            )));
            self::assertSame(0, $this->intValue($conn->fetchOne('SELECT COUNT(*) FROM sand_ai_quota_lease')));
        } finally {
            $this->dropTables($conn);
            $conn->close();
        }
    }

    public function testConcurrentQuotaReservationsUseDatabaseLock(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            throw new \RuntimeException('integration 套件必须有 SAND_TEST_DB_URL');
        }
        if (!function_exists('pcntl_fork')) {
            throw new \RuntimeException('并发集成测试必须有 pcntl');
        }
        $conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        try {
            $this->createTables($conn);
            $conn->close();
            $startFile = sys_get_temp_dir() . '/sand-ai-quota-' . bin2hex(random_bytes(6));
            $children = [];
            for ($worker = 0; $worker < 4; $worker++) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    throw new \RuntimeException('pcntl_fork 失败');
                }
                if ($pid === 0) {
                    try {
                        $child = DriverManager::getConnection(DatabaseUrlParser::parse($url));
                        $clock = new FixedClock();
                        $quota = new DatabaseQuotaStore($child, new FixedIdIssuer(1000 + ($worker * 1000)), $clock);
                        while (!is_file($startFile)) {
                            usleep(1000);
                        }
                        $quota->reserve(1, '2026-11', 40, 0, 100, 0);
                        $child->close();
                        exit(0);
                    } catch (AiException $error) {
                        exit($error->errorCode() === 'AI_QUOTA_EXCEEDED' ? 2 : 1);
                    } catch (\Throwable) {
                        exit(1);
                    }
                }
                $children[] = $pid;
            }
            file_put_contents($startFile, '1', LOCK_EX);
            $success = 0;
            $rejected = 0;
            foreach ($children as $pid) {
                $status = 0;
                pcntl_waitpid($pid, $status);
                if (!is_int($status)) {
                    throw new \RuntimeException('并发子进程状态读取失败');
                }
                self::assertTrue(pcntl_wifexited($status));
                $code = pcntl_wexitstatus($status);
                $success += $code === 0 ? 1 : 0;
                $rejected += $code === 2 ? 1 : 0;
            }
            $conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
            if (is_file($startFile)) {
                unlink($startFile);
            }
            self::assertSame(2, $success);
            self::assertSame(2, $rejected);
            self::assertSame(2, $this->intValue($conn->fetchOne('SELECT COUNT(*) FROM sand_ai_quota_lease')));
        } finally {
            $this->dropTables($conn);
            $conn->close();
        }
    }


    public function testExpiredLeaseSettlementAndConcurrentReserveNeverExceedCap(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            throw new \RuntimeException('integration 套件必须有 SAND_TEST_DB_URL');
        }
        if (!function_exists('pcntl_fork')) {
            throw new \RuntimeException('并发集成测试必须有 pcntl');
        }
        $conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        try {
            $this->createTables($conn);
            $clock = new FixedClock();
            $quota = new DatabaseQuotaStore($conn, new FixedIdIssuer(20000), $clock);
            $lease = $quota->reserve(1, '2026-11', 60, 0, 100, 0, 1);
            $conn->executeStatement(
                'UPDATE sand_ai_quota_lease SET expire_time = :expired WHERE id = :lease',
                ['expired' => '2000-01-01 00:00:00', 'lease' => $lease->leaseId],
            );
            $dir = sys_get_temp_dir() . '/sand-ai-lease-race-' . bin2hex(random_bytes(6));
            if (!mkdir($dir) && !is_dir($dir)) {
                throw new \RuntimeException('配额租约竞态临时目录创建失败');
            }
            $startFile = $dir . '/start';
            $conn->close();
            $pids = [];
            foreach (['settle', 'reserve'] as $index => $mode) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    throw new \RuntimeException('配额租约竞态测试 fork 失败');
                }
                if ($pid === 0) {
                    $result = 'error';
                    try {
                        $child = DriverManager::getConnection(DatabaseUrlParser::parse($url));
                        $childClock = new FixedClock();
                        $childQuota = new DatabaseQuotaStore($child, new FixedIdIssuer(30000 + ($index * 1000)), $childClock);
                        while (!is_file($startFile)) {
                            usleep(1000);
                        }
                        if ($mode === 'settle') {
                            $childQuota->settle($lease, 60, 0);
                            $result = 'settle-ok';
                        } else {
                            try {
                                $childQuota->reserve(1, '2026-11', 50, 0, 100, 0, 1);
                                $result = 'reserve-ok';
                            } catch (AiException $error) {
                                $result = $error->errorCode() === 'AI_QUOTA_EXCEEDED' ? 'quota-rejected' : 'error';
                            }
                        }
                        $child->close();
                    } catch (\Throwable) {
                        $result = 'error';
                    }
                    file_put_contents($dir . '/' . $mode . '.result', $result, LOCK_EX);
                    exit(0);
                }
                $pids[] = $pid;
            }
            file_put_contents($startFile, '1', LOCK_EX);
            foreach ($pids as $pid) {
                pcntl_waitpid($pid, $status);
            }
            $results = [];
            foreach (['settle', 'reserve'] as $mode) {
                $file = $dir . '/' . $mode . '.result';
                $results[$mode] = is_file($file) ? trim((string) file_get_contents($file)) : 'missing';
                if (is_file($file)) {
                    unlink($file);
                }
            }
            if (is_file($startFile)) {
                unlink($startFile);
            }
            rmdir($dir);
            $conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));

            self::assertSame('settle-ok', $results['settle'], implode(',', $results));
            self::assertSame('quota-rejected', $results['reserve'], implode(',', $results));
            self::assertSame(60, $this->intValue($conn->fetchOne(
                'SELECT used_tokens FROM sand_ai_quota WHERE org_id = 1 AND period_month = :period',
                ['period' => '2026-11'],
            )));
        } finally {
            $this->dropTables($conn);
            if ($conn->isConnected()) {
                $conn->close();
            }
        }
    }

    public function testConcurrentConfirmationConsumesOnlyOnce(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            throw new \RuntimeException('integration 套件必须有 SAND_TEST_DB_URL');
        }
        if (!function_exists('pcntl_fork')) {
            throw new \RuntimeException('并发集成测试必须有 pcntl');
        }
        $conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        try {
            $this->createTables($conn);
            $clock = new FixedClock();
            $ids = new FixedIdIssuer(2000);
            $nonce = hash('sha256', 'nonce-concurrent-ai');
            (new DatabaseConfirmationStore($conn, $ids, $clock))->put($nonce, $clock->now()->getTimestamp() + 100);
            $conn->close();
            $startFile = sys_get_temp_dir() . '/sand-ai-confirm-' . bin2hex(random_bytes(6));
            $children = [];
            for ($worker = 0; $worker < 2; $worker++) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    throw new \RuntimeException('pcntl_fork 失败');
                }
                if ($pid === 0) {
                    try {
                        $child = DriverManager::getConnection(DatabaseUrlParser::parse($url));
                        $confirmation = new DatabaseConfirmationStore($child, $ids, $clock);
                        while (!is_file($startFile)) {
                            usleep(1000);
                        }
                        $consumed = $confirmation->consume($nonce, $clock->now()->getTimestamp());
                        $child->close();
                        exit($consumed ? 0 : 2);
                    } catch (\Throwable) {
                        exit(1);
                    }
                }
                $children[] = $pid;
            }
            file_put_contents($startFile, '1', LOCK_EX);
            $success = 0;
            $rejected = 0;
            foreach ($children as $pid) {
                $status = 0;
                pcntl_waitpid($pid, $status);
                if (!is_int($status)) {
                    throw new \RuntimeException('并发子进程状态读取失败');
                }
                self::assertTrue(pcntl_wifexited($status));
                $code = pcntl_wexitstatus($status);
                $success += $code === 0 ? 1 : 0;
                $rejected += $code === 2 ? 1 : 0;
            }
            $conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
            if (is_file($startFile)) {
                unlink($startFile);
            }
            self::assertSame(1, $success);
            self::assertSame(1, $rejected);
        } finally {
            $this->dropTables($conn);
            $conn->close();
        }
    }

    private function seedOrgs(Connection $conn): void
    {
        foreach ([1, 2] as $org) {
            $conn->insert('sand_ai_org_config', [
                'org_id' => $org,
                'enabled' => 1,
                'total_context_tokens' => 1000,
                'reserve_output_tokens' => 100,
                'period_token_quota' => 100,
                'cost_quota_micros' => 100,
                'cost_currency' => 'USD',
                'create_time' => '2026-11-10 00:00:00',
                'update_time' => '2026-11-10 00:00:00',
            ]);
        }
    }

    private function createTables(Connection $conn): void
    {
        $this->dropTables($conn);
        $driver = (string) ($conn->getParams()['driver'] ?? '');
        $time = $driver === 'pdo_mysql' ? 'datetime' : 'timestamptz';
        $bool = $driver === 'pdo_mysql' ? 'tinyint(1)' : 'boolean';
        $auto = $driver === 'pdo_mysql' ? 'int unsigned AUTO_INCREMENT' : 'integer GENERATED BY DEFAULT AS IDENTITY';
        $conn->executeStatement("CREATE TABLE sand_ai_usage (
            id bigint PRIMARY KEY,
            org_id bigint NOT NULL,
            scene varchar(64) NOT NULL,
            operation varchar(16) NOT NULL,
            provider varchar(64) NOT NULL,
            model varchar(128) NOT NULL,
            prompt_tokens bigint NOT NULL,
            completion_tokens bigint NOT NULL,
            cost_micros bigint NOT NULL,
            currency char(3) NOT NULL,
            latency_ms integer NOT NULL,
            succeeded {$bool} NOT NULL,
            failure_kind varchar(32) NULL,
            request_id varchar(128) NOT NULL,
            create_time {$time} NOT NULL
        )");
        $conn->executeStatement("CREATE TABLE sand_ai_tool_audit (
            id bigint PRIMARY KEY,
            org_id bigint NOT NULL,
            actor_id bigint NOT NULL,
            request_id varchar(128) NOT NULL,
            tool varchar(64) NOT NULL,
            tier varchar(16) NOT NULL,
            state varchar(16) NOT NULL,
            error_code varchar(64) NULL,
            input_digest char(64) NOT NULL,
            output_digest char(64) NOT NULL,
            latency_ms integer NOT NULL,
            create_time {$time} NOT NULL
        )");
        $conn->executeStatement("CREATE TABLE sand_ai_confirmation (
            id bigint PRIMARY KEY,
            nonce_hash char(64) NOT NULL,
            expire_time {$time} NOT NULL,
            create_time {$time} NOT NULL
        )");
        $conn->executeStatement("CREATE TABLE sand_ai_org_config (
            id {$auto} PRIMARY KEY,
            org_id bigint NOT NULL,
            enabled {$bool} NOT NULL,
            total_context_tokens integer NOT NULL,
            reserve_output_tokens integer NOT NULL,
            period_token_quota bigint NOT NULL,
            cost_quota_micros bigint NOT NULL,
            cost_currency char(3) NOT NULL,
            create_time {$time} NOT NULL,
            update_time {$time} NOT NULL,
            delete_time {$time} NULL
        )");
        $conn->executeStatement("CREATE TABLE sand_ai_quota (
            id bigint PRIMARY KEY,
            org_id bigint NOT NULL,
            period_month varchar(7) NOT NULL,
            used_tokens bigint NOT NULL,
            used_cost_micros bigint NOT NULL,
            create_time {$time} NOT NULL,
            update_time {$time} NOT NULL
        )");
        $conn->executeStatement("CREATE TABLE sand_ai_quota_lease (
            id bigint PRIMARY KEY,
            org_id bigint NOT NULL,
            period_month varchar(7) NOT NULL,
            reserved_tokens bigint NOT NULL,
            reserved_cost_micros bigint NOT NULL,
            expire_time {$time} NOT NULL,
            create_time {$time} NOT NULL
        )");
        $conn->executeStatement('CREATE UNIQUE INDEX uk_sand_ai_confirmation_nonce_hash ON sand_ai_confirmation (nonce_hash)');
        $conn->executeStatement('CREATE UNIQUE INDEX uk_sand_ai_org_config_org_id ON sand_ai_org_config (org_id)');
        $conn->executeStatement('CREATE UNIQUE INDEX uk_sand_ai_quota_org_period ON sand_ai_quota (org_id, period_month)');
    }

    private function dropTables(Connection $conn): void
    {
        foreach (self::TABLES as $table) {
            $conn->executeStatement('DROP TABLE IF EXISTS ' . $table);
        }
    }

    private function intValue(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new \RuntimeException('数据库计数不是数字');
        }

        return (int) $value;
    }
}
