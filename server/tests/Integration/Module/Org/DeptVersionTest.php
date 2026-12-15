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
use Sandadmin\Tests\Integration\Support\IntegrationSnowflakeFactory;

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
            self::fail('需要 SAND_TEST_DB_URL 指向 PostgreSQL 或 MySQL');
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
        IntegrationSnowflakeFactory::ensureRuntime();
        self::$conn->insert('sand_system_dept', ['name' => '版本测试部']);
        $deptId = (int) self::$conn->lastInsertId();
        self::$conn->insert('sand_system_user', [
            'phone' => '13700000001',
            'nickname' => '版本测试员',
            'password_hash' => password_hash('version-actor-pass', PASSWORD_ARGON2ID),
            'dept_id' => $deptId,
            'is_super' => true,
        ]);
        $this->actor = new OrgActor((int) self::$conn->lastInsertId(), '版本测试员', $deptId, true, ['*']);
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

    public function testStrictModeRejectsMissingOrMalformedVersion(): void
    {
        $dept = self::$kernel->depts->create(['name' => '严格部门'], $this->actor, 'req-s0', '127.0.0.1', null);
        $deptId = OrgSql::int($dept['id']);
        $previous = $_ENV['DB_REQUIRE_DEPT_VERSION'] ?? null;
        $_ENV['DB_REQUIRE_DEPT_VERSION'] = 'true';
        try {
            try {
                self::$kernel->depts->update($deptId, ['name' => '严格部门改'], $this->actor, 'req-s1', '127.0.0.1', null);
                self::fail('严格模式缺 version 必须 422');
            } catch (OrgException $error) {
                self::assertSame(422, $error->status);
                self::assertSame('VALIDATION_FAILED', $error->errorCode);
                self::assertArrayHasKey('version', $error->fields);
            }
            try {
                self::$kernel->depts->remove($deptId, $this->actor, 'req-s2', '127.0.0.1', null);
                self::fail('严格模式删除缺 version 必须 422');
            } catch (OrgException $error) {
                self::assertSame(422, $error->status);
                self::assertSame('VALIDATION_FAILED', $error->errorCode);
            }
            foreach (['0', 'abc', '9223372036854775808', '1.5'] as $bad) {
                try {
                    self::$kernel->depts->update($deptId, ['name' => '严格部门改', 'version' => $bad], $this->actor, 'req-s3', '127.0.0.1', null);
                    self::fail("畸形版本 {$bad} 必须 422");
                } catch (OrgException $error) {
                    self::assertSame(422, $error->status);
                    self::assertSame('VALIDATION_FAILED', $error->errorCode, "version={$bad}");
                }
            }
            self::assertSame('严格部门', self::$conn->fetchOne('SELECT name FROM sand_system_dept WHERE id = ?', [$deptId]));
            self::assertSame(
                0,
                OrgSql::int(self::$conn->fetchOne("SELECT COUNT(*) FROM sand_system_audit_log WHERE request_id IN ('req-s1','req-s2','req-s3')")),
                '被拒绝的写不得留下审计',
            );
        } finally {
            if ($previous === null) {
                unset($_ENV['DB_REQUIRE_DEPT_VERSION']);
            } else {
                $_ENV['DB_REQUIRE_DEPT_VERSION'] = $previous;
            }
        }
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


    public function testDeleteCheckVersionCannotBePairedWithNewerConcurrentEdit(): void
    {
        $dept = self::$kernel->depts->create(['name' => '版测交错部门'], $this->actor, 'req-x1', '127.0.0.1', null);
        $deptId = OrgSql::int($dept['id']);
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $secondConnection = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        try {
            $secondKernel = BizKernel::fromConnection($secondConnection);
            $concurrentCommitted = false;
            // 在 deleteCheck() 首次取得预检版本之后、返回之前，由第二连接真实提交并发更新，
            // 将库内版本推进至 2；若存在二次读版本缺陷，deleteCheck() 将误返 2 导致断言直接失败。
            $check = self::$kernel->depts->deleteCheck(
                $deptId,
                function (int $observedVersion) use ($secondKernel, $deptId, &$concurrentCommitted): void {
                    self::assertSame(1, $observedVersion);
                    $saved = $secondKernel->depts->update($deptId, [
                        'name' => '版测交错部门改',
                        'version' => (string) $observedVersion,
                    ], $this->actor, 'req-x2', '127.0.0.1', null);
                    self::assertSame('2', $saved['version']);
                    $concurrentCommitted = true;
                },
            );
            self::assertTrue($concurrentCommitted, '第二连接并发更新必须在 deleteCheck() 返回前已提交');
            self::assertSame('1', $check['version'], 'deleteCheck() 必须返回首次读到的旧版本，严禁二次读新版本覆盖');
            self::assertSame(2, OrgSql::int(self::$conn->fetchOne('SELECT version FROM sand_system_dept WHERE id = ?', [$deptId])));

            try {
                self::$kernel->depts->remove($deptId, $this->actor, 'req-x3', '127.0.0.1', null, OrgSql::int($check['version']));
                self::fail('预检期间另一连接已提交更新，携旧 If-Match 删除必须返回 409 / STALE_VERSION');
            } catch (OrgException $error) {
                self::assertSame(409, $error->status);
                self::assertSame('STALE_VERSION', $error->errorCode);
            }
            self::assertSame('版测交错部门改', self::$conn->fetchOne('SELECT name FROM sand_system_dept WHERE id = ?', [$deptId]));
        } finally {
            $secondConnection->close();
        }
    }

    public function testStaleVersionWinsBeforeDeptNotEmpty(): void
    {
        $dept = self::$kernel->depts->create(['name' => '版测非空部门'], $this->actor, 'req-n1', '127.0.0.1', null);
        $deptId = OrgSql::int($dept['id']);
        self::$kernel->depts->create(['name' => '版测非空子部门', 'parent_id' => $deptId], $this->actor, 'req-n2', '127.0.0.1', null);
        self::$kernel->depts->update($deptId, [
            'name' => '版测非空部门改',
            'version' => '1',
        ], $this->actor, 'req-n3', '127.0.0.1', null);

        try {
            self::$kernel->depts->remove($deptId, $this->actor, 'req-n4', '127.0.0.1', null, 1);
            self::fail('陈旧 If-Match 必须先报版本冲突');
        } catch (OrgException $error) {
            self::assertSame(409, $error->status);
            self::assertSame('STALE_VERSION', $error->errorCode);
        }
    }

    private static function wipe(): void
    {
        self::$conn->executeStatement("DELETE FROM sand_system_task_run WHERE created_by IN (SELECT id FROM sand_system_user WHERE phone LIKE '137000099%')");
        self::$conn->executeStatement("DELETE FROM sand_system_user WHERE phone LIKE '137000099%' OR phone = '13700000001'");
        self::$conn->executeStatement("DELETE FROM sand_system_role WHERE name LIKE '版测%'");
        $patterns = "name LIKE '版测%' OR name LIKE '版测交错%' OR name LIKE '版测非空%' OR name LIKE '严格%' OR name = '版本测试部'";
        self::$conn->executeStatement('DELETE FROM sand_system_dept WHERE parent_id IS NOT NULL AND (' . $patterns . ')');
        self::$conn->executeStatement('DELETE FROM sand_system_dept WHERE ' . $patterns);
        self::$conn->executeStatement("DELETE FROM sand_system_audit_log WHERE actor_name = '版本测试员'");
    }
}
