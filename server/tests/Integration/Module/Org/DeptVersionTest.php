<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Org;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Http\BizKernel;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Module\Org\DeptRepository;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgSql;

/** 部门 version 乐观锁真库验证：正确版本递增、旧版本 409、负责人清理也推进版本。 */
final class DeptVersionTest extends TestCase
{
    private static Connection $conn;
    private static BizKernel $kernel;
    private OrgActor $actor;

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向 PostgreSQL 或 MySQL');
        }
        self::$conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        self::$kernel = BizKernel::fromConnection(self::$conn);
        self::wipe();
    }

    public static function tearDownAfterClass(): void
    {
        if (!isset(self::$conn)) {
            return;
        }
        self::wipe();
        self::$conn->close();
    }

    protected function setUp(): void
    {
        self::wipe();
        $this->actor = new OrgActor(0, '版本测试员', null, true, ['*']);
    }

    public function testConcurrentUpdateAndDeleteUseVersionPredicate(): void
    {
        $dept = self::$kernel->depts->create(['name' => '版测部门'], $this->actor, 'req-v1', '127.0.0.1', null);
        $deptId = OrgSql::int($dept['id']);
        self::assertSame('1', $dept['version']);

        $saved = self::$kernel->depts->update($deptId, [
            'name' => '版测部门改',
            'version' => '1',
        ], $this->actor, 'req-v2', '127.0.0.1', null);
        self::assertSame('2', $saved['version']);

        try {
            self::$kernel->depts->update($deptId, [
                'name' => '版测部门覆盖',
                'version' => '1',
            ], $this->actor, 'req-v3', '127.0.0.1', null);
            self::fail('旧版本保存必须冲突');
        } catch (OrgException $error) {
            self::assertSame(409, $error->status);
            self::assertSame('STALE_VERSION', $error->errorCode);
        }
        self::assertSame('版测部门改', self::$conn->fetchOne('SELECT name FROM sand_system_dept WHERE id = ?', [$deptId]));
        self::assertSame(
            0,
            OrgSql::int(self::$conn->fetchOne("SELECT COUNT(*) FROM sand_system_audit_log WHERE request_id = 'req-v3' AND succeeded = true")),
            '失败写者不得留下成功审计',
        );
    }

    public function testMalformedVersionIsValidationFailure(): void
    {
        $dept = self::$kernel->depts->create(['name' => '版测坏版本'], $this->actor, 'req-v4', '127.0.0.1', null);

        try {
            self::$kernel->depts->update(OrgSql::int($dept['id']), [
                'name' => '版测坏版本改',
                'version' => 'abc',
            ], $this->actor, 'req-v5', '127.0.0.1', null);
            self::fail('坏版本必须按参数错误拒绝');
        } catch (OrgException $error) {
            self::assertSame(422, $error->status);
            self::assertSame('VALIDATION_FAILED', $error->errorCode);
        }
    }

    public function testDeleteUsesCurrentVersion(): void
    {
        $dept = self::$kernel->depts->create(['name' => '版测删除'], $this->actor, 'req-v6', '127.0.0.1', null);
        $deptId = OrgSql::int($dept['id']);
        $check = self::$kernel->depts->deleteCheck($deptId);
        self::assertSame('1', $check['version']);

        try {
            self::$kernel->depts->remove($deptId, $this->actor, 'req-v7', '127.0.0.1', null, 99);
            self::fail('删除版本不一致必须冲突');
        } catch (OrgException $error) {
            self::assertSame('STALE_VERSION', $error->errorCode);
        }
        self::assertSame(
            0,
            OrgSql::int(self::$conn->fetchOne("SELECT COUNT(*) FROM sand_system_audit_log WHERE request_id = 'req-v7' AND succeeded = true")),
            '失败删除不得留下成功审计',
        );
        self::$kernel->depts->remove($deptId, $this->actor, 'req-v8', '127.0.0.1', null, 1);
        self::assertFalse(self::$conn->fetchOne('SELECT 1 FROM sand_system_dept WHERE id = ?', [$deptId]));
    }

    public function testLeaderClearBumpsVersion(): void
    {
        $dept = self::$kernel->depts->create(['name' => '版测负责人'], $this->actor, 'req-v9', '127.0.0.1', null);
        $role = self::$kernel->roles->create(['name' => '版测角色'], $this->actor, 'req-v10', '127.0.0.1', null);
        $user = self::$kernel->users->create([
            'nickname' => '版测用户',
            'phone' => '13700009901',
            'password' => 'temp-pass-1',
            'dept_id' => $dept['id'],
            'role_ids' => [$role['id']],
        ], $this->actor, 'req-v11', '127.0.0.1', null);
        $deptId = OrgSql::int($dept['id']);
        self::$conn->executeStatement('UPDATE sand_system_dept SET leader_id = ? WHERE id = ?', [OrgSql::int($user['id']), $deptId]);

        $cleared = (new DeptRepository(self::$conn))->clearLeader(OrgSql::int($user['id']));

        self::assertSame(1, $cleared);
        self::assertSame(2, OrgSql::int(self::$conn->fetchOne('SELECT version FROM sand_system_dept WHERE id = ?', [$deptId])));

        self::$conn->executeStatement('UPDATE sand_system_dept SET leader_id = ? WHERE id = ?', [OrgSql::int($user['id']), $deptId]);
        self::$kernel->users->remove(OrgSql::int($user['id']), $this->actor, 'req-v12', '127.0.0.1', null);
        self::assertSame(3, OrgSql::int(self::$conn->fetchOne('SELECT version FROM sand_system_dept WHERE id = ?', [$deptId])), 'UserService 删除联动也必须推进部门版本');
    }

    private static function wipe(): void
    {
        self::$conn->executeStatement("DELETE FROM sand_system_task_run WHERE created_by IN (SELECT id FROM sand_system_user WHERE phone LIKE '137000099%')");
        self::$conn->executeStatement("DELETE FROM sand_system_user WHERE phone LIKE '137000099%'");
        self::$conn->executeStatement("DELETE FROM sand_system_role WHERE name LIKE '版测%'");
        self::$conn->executeStatement("DELETE FROM sand_system_dept WHERE name LIKE '版测%'");
        self::$conn->executeStatement("DELETE FROM sand_system_audit_log WHERE actor_name = '版本测试员'");
    }
}
