<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Tests\Integration\Support;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseConfig;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Task\MappedTaskHandlerFactory;
use Sandadmin\Task\PdoTaskStore;
use Sandadmin\Task\SystemClock;
use Sandadmin\Task\TaskConfig;
use Sandadmin\Task\TaskDispatcher;
use Sandadmin\Task\TaskExecutor;
use Sandadmin\Task\TaskHandlerCatalog;
use Webman\Context;

/**
 * 需要真实数据库的任务集成测试基类，按 SAND_TEST_DB_URL 的 scheme
 * 支持 pgsql 与 mysql 两方言。未设置、解析失败或连不上时直接判失败；
 * 表结构须已应用 0001 基线迁移，测试自身不建表。
 */
abstract class PgTaskCase extends TestCase
{
    protected static ?\PDO $pdo = null;

    protected static bool $available = false;

    protected static int $deptId = 0;

    protected static int $userId = 0;

    protected static int $otherUserId = 0;

    private static ?SqlDialect $dialect = null;

    public static function setUpBeforeClass(): void
    {
        $pdo = self::connect();
        if ($pdo === null) {
            self::$available = false;

            return;
        }
        try {
            self::$dialect = SqlDialect::fromPdo($pdo);
        } catch (\InvalidArgumentException) {
            self::$available = false;

            return;
        }
        try {
            $pdo->query('SELECT 1 FROM sand_system_task_run LIMIT 1');
        } catch (\PDOException) {
            self::$available = false;

            return;
        }
        self::$pdo = $pdo;
        self::$available = true;
        self::ensureFixtureUsers($pdo);
    }

    protected function setUp(): void
    {
        if (!self::$available) {
            self::fail('需要 SAND_TEST_DB_URL 指向已应用基线迁移的 PostgreSQL 或 MySQL');
        }
        // 任务执行器要求干净运行上下文；集成套件同进程复用时，HTTP 中间件
        // 用例留下的请求上下文不能跨用例泄进任务运行时。
        Context::destroy();
        Context::reset();
        self::pdo()->exec('DELETE FROM sand_system_task_run');
    }

    protected function tearDown(): void
    {
        Context::destroy();
    }

    protected static function pdo(): \PDO
    {
        if (self::$pdo === null) {
            throw new \LogicException('测试数据库未连接');
        }

        return self::$pdo;
    }

    protected static function store(): PdoTaskStore
    {
        return new PdoTaskStore(self::pdo());
    }

    protected static function dispatcher(): TaskDispatcher
    {
        return new TaskDispatcher(self::store(), new SystemClock());
    }

    /**
     * @param array<string, mixed> $config
     */
    protected static function executor(array $config = [], ?\Sandadmin\Task\Clock $clock = null): TaskExecutor
    {
        $merged = $config + [
            'lease_seconds' => 60,
            'max_attempts' => 3,
            'timeout_seconds' => 300,
            'default_concurrency' => 4,
            'poll_interval' => 1.0,
            'max_batch' => 10,
            'retry_jitter_basis_points' => 0,
        ];
        $clock ??= new SystemClock();
        $store = self::store();

        return new TaskExecutor(
            $store,
            new MappedTaskHandlerFactory(TaskHandlerCatalog::host()),
            $clock,
            'pg-test-worker',
            TaskConfig::fromArray($merged),
        );
    }

    /**
     * created_by 有外键，测试用户每个类建一次、用完保留（幂等键按手机号复用）。
     */
    private static function ensureFixtureUsers(\PDO $pdo): void
    {
        $dialect = self::$dialect;
        if (!$dialect instanceof SqlDialect) {
            throw new \LogicException('测试数据库方言未初始化');
        }

        $findUser = $pdo->prepare('SELECT id FROM sand_system_user WHERE phone = :phone');
        $dept = $pdo->query("SELECT id FROM sand_system_dept WHERE name = '任务测试部' LIMIT 1");
        $deptId = $dept === false ? false : $dept->fetchColumn();
        if ($deptId === false) {
            $row = $dialect->pdoInsertAndReturn(
                $pdo,
                "INSERT INTO sand_system_dept (name, status) VALUES ('任务测试部', 1)",
                [],
                'sand_system_dept',
                ['id'],
            );
            $deptId = $row['id'] ?? null;
        }
        self::$deptId = is_numeric($deptId) ? (int) $deptId : 0;

        foreach ([self::class, 'other'] as $label) {
            $phone = $label === self::class ? '13900000001' : '13900000002';
            $findUser->execute(['phone' => $phone]);
            $id = $findUser->fetchColumn();
            if ($id === false) {
                $row = $dialect->pdoInsertAndReturn(
                    $pdo,
                    'INSERT INTO sand_system_user (phone, nickname, password_hash, dept_id, status)'
                    . ' VALUES (:phone, :nickname, :hash, :dept, 1)',
                    [
                        'phone' => $phone,
                        'nickname' => '任务测试用户',
                        'hash' => 'test-hash',
                        'dept' => self::$deptId,
                    ],
                    'sand_system_user',
                    ['id'],
                );
                $id = $row['id'] ?? null;
            }
            $id = is_numeric($id) ? (int) $id : 0;
            if ($id > 0) {
                $orgStatement = $pdo->query("SELECT id FROM sand_system_org WHERE org_key = 'default' AND delete_time IS NULL LIMIT 1");
                $orgId = $orgStatement instanceof \PDOStatement ? $orgStatement->fetchColumn() : false;
                if (is_numeric($orgId)) {
                    $member = $pdo->prepare('SELECT user_id FROM sand_system_org_member WHERE org_id = :org AND user_id = :user');
                    $member->execute(['org' => (int) $orgId, 'user' => $id]);
                    if ($member->fetchColumn() === false) {
                        $insertMember = $pdo->prepare('INSERT INTO sand_system_org_member (org_id, user_id, is_default, status) VALUES (:org, :user, :is_default, 1)');
                        $insertMember->execute(['org' => (int) $orgId, 'user' => $id, 'is_default' => $dialect->isMysql() ? 1 : 'true']);
                    }
                }
            }
            if ($label === self::class) {
                self::$userId = $id;
            } else {
                self::$otherUserId = $id;
            }
        }
    }

    /**
     * 只按 SAND_TEST_DB_URL 建一条 PDO 连接，解析与 DSN 生成走
     * DatabaseConfig，不再手写 scheme 判断。
     */
    /** 双 worker 用例使用独立连接，避免把同一 PDO 的状态误当跨进程并发证明。 */
    protected static function freshConnection(): ?\PDO
    {
        return self::connect();
    }

    private static function connect(): ?\PDO
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            return null;
        }
        try {
            $config = DatabaseConfig::normalize(['url' => $url]);
        } catch (\InvalidArgumentException) {
            return null;
        }
        try {
            return new \PDO(
                DatabaseConfig::buildPdoDsn($config),
                $config['user'],
                $config['password'],
                [
                    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                ]
            );
        } catch (\PDOException) {
            return null;
        }
    }
}
