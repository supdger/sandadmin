<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Support;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseConfig;
use Sandadmin\Infra\Db\SqlDialect;

/**
 * 需要真实数据库的文件模块集成测试基类，按 SAND_TEST_DB_URL 的 scheme
 * 支持 pgsql 与 mysql 两方言。未设置、解析失败或连不上时 fail-closed；
 * 表结构须已应用 0001 基线迁移，测试自身不建表。
 */
abstract class PgFileCase extends TestCase
{
    protected static ?\PDO $pdo = null;

    protected static bool $available = false;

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
            $pdo->query('SELECT 1 FROM sand_system_file LIMIT 1');
            $pdo->query('SELECT 1 FROM sand_system_file_usage LIMIT 1');
            $pdo->query('SELECT 1 FROM sand_system_task_run LIMIT 1');
            $pdo->query('SELECT 1 FROM sand_system_idempotency_key LIMIT 1');
            $pdo->query('SELECT 1 FROM sand_system_upload_task LIMIT 1');
            $pdo->query('SELECT 1 FROM sand_system_upload_chunk LIMIT 1');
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
            throw new \RuntimeException('需要 SAND_TEST_DB_URL 指向已应用基线迁移的 PostgreSQL 或 MySQL');
        }
        self::pdo()->exec('DELETE FROM sand_system_upload_chunk');
        self::pdo()->exec('DELETE FROM sand_system_upload_task');
        self::pdo()->exec('DELETE FROM sand_system_file_usage');
        self::pdo()->exec('DELETE FROM sand_system_file');
        self::pdo()->exec('DELETE FROM sand_system_task_run');
        self::pdo()->exec('DELETE FROM sand_system_idempotency_key');
    }

    protected static function pdo(): \PDO
    {
        if (self::$pdo === null) {
            throw new \LogicException('测试数据库未连接');
        }

        return self::$pdo;
    }

    /**
     * PostgreSQL 与 MySQL 的时间差表达式不同，只放在测试基类中组装。
     */
    protected static function moveIdempotencyTime(
        int $userId,
        string $key,
        int $createHoursAgo,
        int $expireHoursAgo,
    ): void {
        $dialect = self::$dialect;
        if (!$dialect instanceof SqlDialect) {
            throw new \LogicException('测试数据库方言未初始化');
        }
        $statement = self::pdo()->prepare(
            'UPDATE sand_system_idempotency_key'
            . ' SET create_time = CURRENT_TIMESTAMP - ' . $dialect->intervalExpression($createHoursAgo, 'hours') . ','
            . ' expire_time = CURRENT_TIMESTAMP - ' . $dialect->intervalExpression($expireHoursAgo, 'hours')
            . ' WHERE user_id = :user_id AND ' . $dialect->identifier('key') . ' = :key'
        );
        $statement->execute(['user_id' => $userId, 'key' => $key]);
    }

    protected static function readIdempotencyLifetimeSeconds(int $userId, string $key): int
    {
        $dialect = self::$dialect;
        if (!$dialect instanceof SqlDialect) {
            throw new \LogicException('测试数据库方言未初始化');
        }
        $difference = $dialect->isPostgresql()
            ? 'EXTRACT(EPOCH FROM (expire_time - create_time))'
            : 'TIMESTAMPDIFF(SECOND, create_time, expire_time)';
        $statement = self::pdo()->prepare(
            'SELECT ' . $difference . ' FROM sand_system_idempotency_key'
            . ' WHERE user_id = :user_id AND ' . $dialect->identifier('key') . ' = :key'
        );
        $statement->execute(['user_id' => $userId, 'key' => $key]);
        $seconds = $statement->fetchColumn();
        if (!is_numeric($seconds)) {
            throw new \RuntimeException('幂等测试行不存在');
        }

        return (int) round((float) $seconds);
    }

    /**
     * created_by/uploader_id 有外键，测试用户每个类建一次、用完保留。
     */
    private static function ensureFixtureUsers(\PDO $pdo): void
    {
        $dialect = self::$dialect;
        if (!$dialect instanceof SqlDialect) {
            throw new \LogicException('测试数据库方言未初始化');
        }

        $findDept = $pdo->prepare("SELECT id FROM sand_system_dept WHERE name = '文件测试部' LIMIT 1");
        $findDept->execute();
        $deptId = $findDept->fetchColumn();
        if ($deptId === false) {
            $row = $dialect->pdoInsertAndReturn(
                $pdo,
                "INSERT INTO sand_system_dept (name, status) VALUES ('文件测试部', 1)",
                [],
                'sand_system_dept',
                ['id'],
            );
            $deptId = $row['id'] ?? false;
        }
        $deptId = is_numeric($deptId) ? (int) $deptId : 0;

        $findUser = $pdo->prepare('SELECT id FROM sand_system_user WHERE phone = :phone');
        foreach ([self::class => '13900000011', 'other' => '13900000012'] as $label => $phone) {
            $findUser->execute(['phone' => $phone]);
            $id = $findUser->fetchColumn();
            if ($id === false) {
                $row = $dialect->pdoInsertAndReturn(
                    $pdo,
                    'INSERT INTO sand_system_user (phone, nickname, password_hash, dept_id, status)'
                    . ' VALUES (:phone, :nickname, :hash, :dept, 1)',
                    [
                        'phone' => $phone,
                        'nickname' => '文件测试用户',
                        'hash' => 'test-hash',
                        'dept' => $deptId,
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
