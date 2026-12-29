<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Org;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Plugin\PluginAssemblyInitializer;
use Sandadmin\Application\Plugin\PluginStateWriter;
use Sandadmin\Http\BizKernel;
use Sandadmin\Http\ScheduleHttp;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Module\Dict\DictException;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Package\PackageOps;
use Sandadmin\Task\StoredExportResolver;
use Sandadmin\Task\TaskRun;
use Sandadmin\Task\TaskState;
use Sandadmin\Tests\Integration\Support\IntegrationSnowflakeFactory;

/**
 * 用户、部门、角色、岗位、选项的写后回读，以及定时任务时间错误码。
 * 按 SAND_TEST_DB_URL 的 scheme 支持 pgsql 与 mysql 两套库，须已应用基线迁移。
 */
final class OrgFlowTest extends TestCase
{
    private static Connection $conn;
    private static SqlDialect $dialect;
    private static BizKernel $kernel;
    private OrgActor $actor;

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向 PostgreSQL 或 MySQL');
        }
        self::$conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        self::$dialect = SqlDialect::fromConnection(self::$conn);
        self::$kernel = BizKernel::fromConnection(self::$conn);
        self::ensureDictRefTable();
        self::wipe();
    }

    /**
     * 兼容只应用到老迁移的测试库：0005 已含此表时下列语句全是空操作。
     * MySQL 没有 CREATE INDEX IF NOT EXISTS，先查 information_schema 再补。
     */
    private static function ensureDictRefTable(): void
    {
        if (self::$dialect->isPostgresql()) {
            self::$conn->executeStatement(
                'CREATE TABLE IF NOT EXISTS sand_system_dict_item_ref ('
                . ' item_id bigint NOT NULL,'
                . ' subject_type varchar(64) NOT NULL,'
                . ' subject_id varchar(64) NOT NULL,'
                . ' create_time timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,'
                . ' CONSTRAINT pk_sand_system_dict_item_ref PRIMARY KEY (item_id, subject_type, subject_id),'
                . ' CONSTRAINT fk_sand_system_dict_item_ref_item FOREIGN KEY (item_id)'
                . ' REFERENCES sand_system_dict_item (id) ON DELETE CASCADE)'
            );
            self::$conn->executeStatement(
                'CREATE INDEX IF NOT EXISTS ix_sand_system_dict_item_ref_subject'
                . ' ON sand_system_dict_item_ref (subject_type, subject_id)'
            );

            return;
        }
        self::$conn->executeStatement(
            'CREATE TABLE IF NOT EXISTS sand_system_dict_item_ref ('
            . ' item_id bigint NOT NULL,'
            . ' subject_type varchar(64) NOT NULL,'
            . ' subject_id varchar(64) NOT NULL,'
            . ' create_time datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,'
            . ' CONSTRAINT pk_sand_system_dict_item_ref PRIMARY KEY (item_id, subject_type, subject_id),'
            . ' CONSTRAINT fk_sand_system_dict_item_ref_item FOREIGN KEY (item_id)'
            . ' REFERENCES sand_system_dict_item (id) ON DELETE CASCADE)'
            . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin'
        );
        $indexCount = self::$conn->fetchOne(
            'SELECT COUNT(*) FROM information_schema.statistics'
            . ' WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?',
            ['sand_system_dict_item_ref', 'ix_sand_system_dict_item_ref_subject'],
        );
        if (OrgSql::int($indexCount) === 0) {
            self::$conn->executeStatement(
                'CREATE INDEX ix_sand_system_dict_item_ref_subject'
                . ' ON sand_system_dict_item_ref (subject_type, subject_id)'
            );
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$conn)) {
            self::wipe();
            self::$conn->close();
        }
    }

    protected function setUp(): void
    {
        IntegrationSnowflakeFactory::ensureRuntime();
        self::wipe();
        $this->actor = $this->newSudoActor('flowroot', '13700009901', '测试账号');
    }

    public function testUserRenameRereadAndDuplicates(): void
    {
        $dept = self::$kernel->depts->create(['name' => '甲测部门'], $this->actor, 'req-dept', '127.0.0.1', null);
        $role = self::$kernel->roles->create(['name' => '甲测角色'], $this->actor, 'req-role', '127.0.0.1', null);
        $created = self::$kernel->users->create([
            'nickname' => '甲测用户',
            'phone' => '13700009001',
            'username' => 'bizuser',
            'password' => 'temp-pass-1',
            'dept_id' => $dept['id'],
            'role_ids' => [$role['id']],
        ], $this->actor, 'req-user', '127.0.0.1', null);
        $this->assertSame('甲测用户', $created['nickname']);
        $renamed = self::$kernel->users->update(OrgSql::int($created['id']), [
            'nickname' => '甲测改名',
            'phone' => '13700009001',
            'username' => 'bizuser',
            'dept_id' => $dept['id'],
            'role_ids' => [$role['id']],
        ], $this->actor, 'req-user-2', '127.0.0.1', null);
        $again = self::$kernel->users->show(OrgSql::int($created['id']));
        $this->assertSame('甲测改名', $renamed['nickname']);
        $this->assertSame('甲测改名', $again['nickname']);

        // 审计证据链字段保留，changes 里的用户昵称写前脱敏
        $auditRow = self::$conn->fetchAssociative(
            "SELECT * FROM sand_system_audit_log WHERE request_id = 'req-user-2' AND module = 'user' AND action = 'update'",
        );
        $this->assertIsArray($auditRow);
        $this->assertSame('测试账号', $auditRow['actor_name']);
        $this->assertSame('保存了用户甲测改名', $auditRow['action_text']);
        $this->assertSame('user', $auditRow['target_type']);
        $this->assertSame((string) OrgSql::int($created['id']), OrgSql::str($auditRow['target_id']));
        $this->assertSame('甲测改名', $auditRow['target_label']);
        $changesJson = $auditRow['changes'] ?? null;
        $this->assertIsString($changesJson);
        $auditChanges = json_decode($changesJson, true);
        $this->assertIsArray($auditChanges);
        $nicknameChange = $auditChanges['nickname'] ?? null;
        $this->assertIsArray($nicknameChange);
        $this->assertSame('[已脱敏]', $nicknameChange['before'] ?? null);
        $this->assertSame('[已脱敏]', $nicknameChange['after'] ?? null);
        $this->assertStringNotContainsString('甲测用户', $changesJson);
        $this->assertStringNotContainsString('甲测改名', $changesJson);

        try {
            self::$kernel->users->create([
                'nickname' => '另一个',
                'phone' => '13700009002',
                'username' => 'bizuser',
                'password' => 'temp-pass-1',
                'dept_id' => $dept['id'],
                'role_ids' => [$role['id']],
            ], $this->actor, 'req-dup-user', '127.0.0.1', null);
            $this->fail('重复登录账号应被拒绝');
        } catch (OrgException $error) {
            $this->assertSame('USERNAME_TAKEN', $error->errorCode);
        }

        try {
            self::$kernel->users->create([
                'nickname' => '另一个',
                'phone' => '13700009001',
                'username' => 'otheruser',
                'password' => 'temp-pass-1',
                'dept_id' => $dept['id'],
                'role_ids' => [$role['id']],
            ], $this->actor, 'req-dup-phone', '127.0.0.1', null);
            $this->fail('重复手机号应被拒绝');
        } catch (OrgException $error) {
            $this->assertSame(422, $error->status);
            $this->assertSame('VALIDATION_FAILED', $error->errorCode);
            $this->assertSame('这个手机号已经有人用了', $error->fields['phone'][0] ?? '');
        }
    }

    public function testDeptRenameAndBlockedDelete(): void
    {
        $dept = self::$kernel->depts->create(['name' => '甲测部门'], $this->actor, 'req-d1', '127.0.0.1', null);
        $renamed = self::$kernel->depts->update(OrgSql::int($dept['id']), ['name' => '甲测部门改'], $this->actor, 'req-d2', '127.0.0.1', null);
        $this->assertSame('甲测部门改', $renamed['name']);
        try {
            self::$kernel->depts->create(['name' => '甲测部门改'], $this->actor, 'req-d3', '127.0.0.1', null);
            $this->fail('同级重名应被拒绝');
        } catch (OrgException $error) {
            $this->assertSame('DEPT_NAME_TAKEN', $error->errorCode);
        }
        $role = self::$kernel->roles->create(['name' => '甲测角色'], $this->actor, 'req-r', '127.0.0.1', null);
        self::$kernel->users->create([
            'nickname' => '甲测用户',
            'phone' => '13700009011',
            'password' => 'temp-pass-1',
            'dept_id' => $dept['id'],
            'role_ids' => [$role['id']],
        ], $this->actor, 'req-u', '127.0.0.1', null);
        try {
            self::$kernel->depts->remove(OrgSql::int($dept['id']), $this->actor, 'req-d4', '127.0.0.1', null);
            $this->fail('有人的部门不能删');
        } catch (OrgException $error) {
            $this->assertSame('DEPT_NOT_EMPTY', $error->errorCode);
        }
    }

    public function testDeptUpdateChecksBaseVersion(): void
    {
        $dept = self::$kernel->depts->create(['name' => '甲测并发部门'], $this->actor, 'req-cv-d1', '127.0.0.1', null);
        $deptId = OrgSql::int($dept['id']);
        $seen = OrgSql::str($dept['update_time'] ?? null);
        $this->assertNotSame('', $seen);

        $renamed = self::$kernel->depts->update($deptId, [
            'name' => '甲测并发部门改',
            'base_version' => $seen,
        ], $this->actor, 'req-cv-d2', '127.0.0.1', null);
        $this->assertSame('甲测并发部门改', $renamed['name']);

        // 模拟另一个人先保存：直接把 update_time 改到新值；时间字面量按方言格式化
        self::$conn->executeStatement(
            'UPDATE sand_system_dept SET update_time = ? WHERE id = ?',
            [
                self::$dialect->formatTime(new \DateTimeImmutable('2030-01-01 00:00:00', new \DateTimeZone('UTC'))),
                $deptId,
            ],
        );
        try {
            self::$kernel->depts->update($deptId, [
                'name' => '甲测并发部门再改',
                'base_version' => OrgSql::str($renamed['update_time'] ?? null),
            ], $this->actor, 'req-cv-d3', '127.0.0.1', null);
            $this->fail('旧版本保存应被拒绝');
        } catch (OrgException $error) {
            $this->assertSame(409, $error->status);
            $this->assertSame('STALE_VERSION', $error->errorCode);
        }
        $this->assertSame('甲测并发部门改', OrgSql::str(self::$conn->fetchOne(
            'SELECT name FROM sand_system_dept WHERE id = ?',
            [$deptId],
        )));

        try {
            self::$kernel->depts->update($deptId, [
                'name' => '甲测并发部门坏值',
                'base_version' => 'not-a-time',
            ], $this->actor, 'req-cv-d4', '127.0.0.1', null);
            $this->fail('解析不出的版本应被拒绝');
        } catch (OrgException $error) {
            $this->assertSame(409, $error->status);
            $this->assertSame('STALE_VERSION', $error->errorCode);
        }
    }

    public function testRoleRenameDuplicateAndStalePermission(): void
    {
        $role = self::$kernel->roles->create(['name' => '甲测角色'], $this->actor, 'req-r1', '127.0.0.1', null);
        $renamed = self::$kernel->roles->update(OrgSql::int($role['id']), ['name' => '甲测角色改'], $this->actor, 'req-r2', '127.0.0.1', null);
        $this->assertSame('甲测角色改', $renamed['name']);
        self::$kernel->roles->create(['name' => '甲测另一个'], $this->actor, 'req-r3', '127.0.0.1', null);
        try {
            self::$kernel->roles->update(OrgSql::int($role['id']), ['name' => '甲测另一个'], $this->actor, 'req-r4', '127.0.0.1', null);
            $this->fail('角色重名应被拒绝');
        } catch (OrgException $error) {
            $this->assertSame('ROLE_NAME_TAKEN', $error->errorCode);
        }
        $perms = self::$kernel->roles->permissions(OrgSql::int($role['id']));
        try {
            self::$kernel->roles->savePermissions(OrgSql::int($role['id']), [
                'data_scope' => 'self',
                'dept_ids' => [],
                'permission_codes' => ['system:user:index'],
                'base_version' => OrgSql::int($perms['base_version'] ?? 0) + 9,
            ], $this->actor, 'req-r5', '127.0.0.1', null);
            $this->fail('版本不对应被拒绝');
        } catch (OrgException $error) {
            $this->assertSame('STALE_VERSION', $error->errorCode);
        }
    }

    public function testSavePermissionsRoutesAuditReadThroughGrantPolicy(): void
    {
        $role = self::$kernel->roles->create(['name' => '甲测审计授权角色'], $this->actor, 'req-ag-1', '127.0.0.1', null);
        $roleId = OrgSql::int($role['id']);
        // 操作人本人不持有全局审计读取时，哪怕拥有其它权限也不得把它转授给角色。
        $plain = $this->newLimitedSudoActor('auditplain', '13700009111', '普通操作人', ['system:user:index']);
        $perms = self::$kernel->roles->permissions($roleId);
        try {
            self::$kernel->roles->savePermissions($roleId, [
                'data_scope' => 'self',
                'dept_ids' => [],
                'permission_codes' => ['system:audit:global-read'],
                'base_version' => OrgSql::int($perms['base_version'] ?? 0),
            ], $plain, 'req-ag-2', '127.0.0.1', null);
            $this->fail('未持有全局审计读取的操作人不得转授该权限');
        } catch (OrgException $error) {
            $this->assertSame(403, $error->status);
        }
        $deniedAudit = self::$conn->fetchAssociative(
            "SELECT * FROM sand_system_audit_log WHERE request_id = 'req-ag-2' AND module = 'role'",
        );
        $this->assertIsArray($deniedAudit, '越级拒绝必须落失败审计');
        $this->assertSame('拒绝了角色甲测审计授权角色的越级权限保存', $deniedAudit['action_text']);

        // 本人显式持有该权限（非超管）时可以落账，证明收口没有收紧成超管专属。
        $holder = $this->newLimitedSudoActor('auditholder', '13700009112', '审计持有人', ['system:audit:global-read']);
        $perms = self::$kernel->roles->permissions($roleId);
        $saved = self::$kernel->roles->savePermissions($roleId, [
            'data_scope' => 'self',
            'dept_ids' => [],
            'permission_codes' => ['system:audit:global-read'],
            'base_version' => OrgSql::int($perms['base_version'] ?? 0),
        ], $holder, 'req-ag-3', '127.0.0.1', null);
        $this->assertSame(0, $saved['affected_users'], '角色未分配给任何人时受影响用户数为零');
        $granted = self::$conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_role_permission WHERE role_id = ? AND permission_code = ?',
            [$roleId, 'system:audit:global-read'],
        );
        $this->assertSame(1, OrgSql::int($granted), '持有人保存后审计读取必须真实落账');

        // 同一授权判断还必须管住复制、删除替换、新建用户、编辑用户和直接分配角色。
        try {
            self::$kernel->roles->copy($roleId, ['name' => '甲测越级复制'], $plain, 'req-ag-copy-no', '127.0.0.1', null);
            $this->fail('未持有全局审计读取的操作人不得复制携带该权限的角色');
        } catch (OrgException $error) {
            $this->assertSame(403, $error->status);
        }
        $copied = self::$kernel->roles->copy($roleId, ['name' => '甲测合规复制'], $holder, 'req-ag-copy-ok', '127.0.0.1', null);
        $copiedId = OrgSql::int($copied['id']);
        $this->assertSame(1, OrgSql::int(self::$conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_role_permission WHERE role_id = ? AND permission_code = ?',
            [$copiedId, 'system:audit:global-read'],
        )), '合规复制必须保留原角色的审计授权');

        $dept = self::$kernel->depts->create(['name' => '甲测审计部门'], $this->actor, 'req-ag-d1', '127.0.0.1', null);
        $deptId = OrgSql::int($dept['id']);
        $ordinary = self::$kernel->roles->create(['name' => '甲测普通角色'], $this->actor, 'req-ag-r1', '127.0.0.1', null);
        $ordinaryId = OrgSql::int($ordinary['id']);
        $createBody = [
            'nickname' => '甲测越级用户',
            'phone' => '13700009101',
            'username' => 'auditdenyuser',
            'password' => 'temp-pass-1',
            'dept_id' => $deptId,
            'role_ids' => [$roleId],
        ];
        try {
            self::$kernel->users->create($createBody, $plain, 'req-ag-create-no', '127.0.0.1', null);
            $this->fail('未持有全局审计读取的操作人不得创建携带该权限角色的用户');
        } catch (OrgException $error) {
            $this->assertSame(403, $error->status);
        }
        $this->assertSame(0, OrgSql::int(self::$conn->fetchOne(
            "SELECT COUNT(*) FROM sand_system_user WHERE username = 'auditdenyuser'",
        )), '越级新建失败后不得留下用户');

        $target = self::$kernel->users->create([
            'nickname' => '甲测分配目标',
            'phone' => '13700009102',
            'username' => 'audittarget',
            'password' => 'temp-pass-1',
            'dept_id' => $deptId,
            'role_ids' => [$ordinaryId],
        ], $this->actor, 'req-ag-target', '127.0.0.1', null);
        $targetId = OrgSql::int($target['id']);
        try {
            self::$kernel->users->update($targetId, [
                'nickname' => '甲测分配目标',
                'phone' => '13700009102',
                'dept_id' => $deptId,
                'role_ids' => [$ordinaryId, $roleId],
            ], $plain, 'req-ag-update-no', '127.0.0.1', null);
            $this->fail('未持有全局审计读取的操作人不得在编辑用户时追加该角色');
        } catch (OrgException $error) {
            $this->assertSame(403, $error->status);
        }
        try {
            self::$kernel->users->assignRoles($targetId, [$ordinaryId, $roleId], $plain, 'req-ag-assign-no', '127.0.0.1', null);
            $this->fail('未持有全局审计读取的操作人不得直接分配该角色');
        } catch (OrgException $error) {
            $this->assertSame(403, $error->status);
        }
        self::$kernel->users->assignRoles($targetId, [$ordinaryId, $roleId], $holder, 'req-ag-assign-ok', '127.0.0.1', null);
        $this->assertSame(1, OrgSql::int(self::$conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_user_role WHERE user_id = ? AND role_id = ?',
            [$targetId, $roleId],
        )), '合规分配必须真实落账');

        $obsolete = self::$kernel->roles->create(['name' => '甲测待删角色'], $this->actor, 'req-ag-r2', '127.0.0.1', null);
        $obsoleteId = OrgSql::int($obsolete['id']);
        try {
            self::$kernel->roles->remove($obsoleteId, $roleId, $plain, 'req-ag-delete-no', '127.0.0.1', null);
            $this->fail('未持有全局审计读取的操作人不得用删除替换转授该权限');
        } catch (OrgException $error) {
            $this->assertSame(403, $error->status);
        }
        self::$kernel->roles->remove($obsoleteId, $roleId, $holder, 'req-ag-delete-ok', '127.0.0.1', null);
    }

    public function testPostRenameAndDuplicate(): void
    {
        $post = self::$kernel->posts->create(['name' => '甲测岗位'], $this->actor, 'req-p1', '127.0.0.1', null);
        $renamed = self::$kernel->posts->update(OrgSql::int($post['id']), ['name' => '甲测岗位改'], $this->actor, 'req-p2', '127.0.0.1', null);
        $this->assertSame('甲测岗位改', $renamed['name']);
        $shown = self::$kernel->posts->show(OrgSql::int($post['id']));
        $this->assertSame('甲测岗位改', $shown['name']);
        try {
            self::$kernel->posts->create(['name' => '甲测岗位改'], $this->actor, 'req-p3', '127.0.0.1', null);
            $this->fail('岗位重名应被拒绝');
        } catch (OrgException $error) {
            $this->assertSame('POST_NAME_TAKEN', $error->errorCode);
        }
    }

    public function testDictTypeAndItemRename(): void
    {
        $type = self::$kernel->dicts->createType(['name' => '甲测选项组'], $this->actor, 'req-t1', '127.0.0.1', null);
        $renamed = self::$kernel->dicts->updateType(OrgSql::int($type['id']), ['name' => '甲测选项组改'], $this->actor, 'req-t2', '127.0.0.1', null);
        $this->assertSame('甲测选项组改', $renamed['name']);
        $item = self::$kernel->dicts->createItem(OrgSql::int($type['id']), ['label' => '甲测选项'], $this->actor, 'req-i1', '127.0.0.1', null);
        $itemRenamed = self::$kernel->dicts->updateItem(OrgSql::int($item['id']), ['label' => '甲测选项改'], $this->actor, 'req-i2', '127.0.0.1', null);
        $this->assertSame('甲测选项改', $itemRenamed['label']);
        $this->assertFalse($itemRenamed['used']);
        try {
            self::$kernel->dicts->createType(['name' => '甲测选项组改'], $this->actor, 'req-t3', '127.0.0.1', null);
            $this->fail('选项组重名应被拒绝');
        } catch (DictException $error) {
            $this->assertSame('DICT_TYPE_TAKEN', $error->errorCode);
        }
    }

    public function testRenameKeepsDisabledStatus(): void
    {
        $dept = self::$kernel->depts->create(
            ['name' => '甲测停用部门', 'status' => 'disabled'],
            $this->actor,
            'req-st-d1',
            '127.0.0.1',
            null,
        );
        $deptKept = self::$kernel->depts->update(
            OrgSql::int($dept['id']),
            ['name' => '甲测停用部门改'],
            $this->actor,
            'req-st-d2',
            '127.0.0.1',
            null,
        );
        $this->assertSame('disabled', $deptKept['status']);

        $role = self::$kernel->roles->create(
            ['name' => '甲测停用角色', 'status' => 'disabled'],
            $this->actor,
            'req-st-r1',
            '127.0.0.1',
            null,
        );
        $roleKept = self::$kernel->roles->update(
            OrgSql::int($role['id']),
            ['name' => '甲测停用角色改'],
            $this->actor,
            'req-st-r2',
            '127.0.0.1',
            null,
        );
        $this->assertSame('disabled', $roleKept['status']);

        $post = self::$kernel->posts->create(
            ['name' => '甲测停用岗位', 'status' => 'disabled'],
            $this->actor,
            'req-st-p1',
            '127.0.0.1',
            null,
        );
        $postKept = self::$kernel->posts->update(
            OrgSql::int($post['id']),
            ['name' => '甲测停用岗位改'],
            $this->actor,
            'req-st-p2',
            '127.0.0.1',
            null,
        );
        $this->assertSame('disabled', $postKept['status']);

        $user = self::$kernel->users->create([
            'nickname' => '甲测停用用户',
            'phone' => '13700009021',
            'password' => 'temp-pass-1',
            'dept_id' => $dept['id'],
            'role_ids' => [$role['id']],
            'status' => 'disabled',
        ], $this->actor, 'req-st-u1', '127.0.0.1', null);
        $userKept = self::$kernel->users->update(OrgSql::int($user['id']), [
            'nickname' => '甲测停用用户改',
            'phone' => '13700009021',
            'dept_id' => $dept['id'],
            'role_ids' => [$role['id']],
        ], $this->actor, 'req-st-u2', '127.0.0.1', null);
        $this->assertSame('disabled', $userKept['status']);

        $type = self::$kernel->dicts->createType(['name' => '甲测停用组'], $this->actor, 'req-st-t1', '127.0.0.1', null);
        $item = self::$kernel->dicts->createItem(
            OrgSql::int($type['id']),
            ['label' => '甲测停用项', 'status' => 'disabled'],
            $this->actor,
            'req-st-i1',
            '127.0.0.1',
            null,
        );
        $this->assertSame('disabled', $item['status']);
        $itemKept = self::$kernel->dicts->updateItem(
            OrgSql::int($item['id']),
            ['label' => '甲测停用项改'],
            $this->actor,
            'req-st-i2',
            '127.0.0.1',
            null,
        );
        $this->assertSame('甲测停用项改', $itemKept['label']);
        $this->assertSame('disabled', $itemKept['status']);

        $enabled = self::$kernel->dicts->updateItem(
            OrgSql::int($item['id']),
            ['label' => '甲测停用项改', 'status' => 'enabled'],
            $this->actor,
            'req-st-i3',
            '127.0.0.1',
            null,
        );
        $this->assertSame('enabled', $enabled['status']);
    }

    public function testProfileReadsNamePhoneAndDept(): void
    {
        $dept = self::$kernel->depts->create(['name' => '甲测资料部门'], $this->actor, 'req-pf-d', '127.0.0.1', null);
        $role = self::$kernel->roles->create(['name' => '甲测资料角色'], $this->actor, 'req-pf-r', '127.0.0.1', null);
        $user = self::$kernel->users->create([
            'nickname' => '甲测资料人',
            'phone' => '13700009022',
            'username' => 'pfuser',
            'password' => 'temp-pass-1',
            'dept_id' => $dept['id'],
            'role_ids' => [$role['id']],
        ], $this->actor, 'req-pf-u', '127.0.0.1', null);
        $profile = self::$kernel->users->profile(OrgSql::int($user['id']));
        $this->assertSame('甲测资料人', $profile['nickname']);
        $this->assertSame('13700009022', $profile['phone']);
        $this->assertSame('甲测资料部门', $profile['dept_name']);
        $this->assertSame('pfuser', $profile['username']);
        $roleNames = [];
        $rawNames = $profile['role_names'];
        if (is_array($rawNames)) {
            foreach ($rawNames as $name) {
                if (is_string($name)) {
                    $roleNames[] = $name;
                }
            }
        }
        $this->assertContains('甲测资料角色', $roleNames);

        $saved = self::$kernel->users->updateProfile(OrgSql::int($user['id']), [
            'nickname' => '甲测资料改',
            'phone' => '13700009022',
        ], $this->actor, 'req-pf-up', '127.0.0.1', null);
        $this->assertSame('甲测资料改', $saved['nickname']);
        $this->assertSame('甲测资料部门', $saved['dept_name']);
        $again = self::$kernel->users->show(OrgSql::int($user['id']));
        $this->assertSame('enabled', $again['status']);
    }

    public function testCreateSameKeyInsertsOnce(): void
    {
        $dept = self::$kernel->depts->create(['name' => '幂等底部门'], $this->actor, 'req-base-dept', '127.0.0.1', null);
        $role = self::$kernel->roles->create(['name' => '幂等底角色'], $this->actor, 'req-base-role', '127.0.0.1', null);
        $owner = self::$kernel->users->create([
            'nickname' => '幂等操作人',
            'phone' => '13700009100',
            'username' => 'idemowner',
            'password' => 'temp-pass-1',
            'dept_id' => $dept['id'],
            'role_ids' => [$role['id']],
        ], $this->actor, 'req-owner', '127.0.0.1', null);
        $actor = new OrgActor(OrgSql::int($owner['id']), '幂等操作人', null, true, ['*']);

        $body = ['name' => '幂等部门'];
        $first = self::$kernel->depts->create($body, $actor, 'req-idem-d1', '127.0.0.1', null, 'idem-dept-1');
        $second = self::$kernel->depts->create($body, $actor, 'req-idem-d2', '127.0.0.1', null, 'idem-dept-1');
        $this->assertSame($first['id'], $second['id']);
        $this->assertSame(1, $this->rowsMatching("SELECT COUNT(*) FROM sand_system_dept WHERE name = '幂等部门'"));
        $this->assertSame(1, $this->rowsMatching("SELECT COUNT(*) FROM sand_system_idempotency_key WHERE " . self::quoteKeyColumn() . " = 'idem-dept-1'"));

        try {
            self::$kernel->depts->create(['name' => '幂等部门另'], $actor, 'req-idem-d3', '127.0.0.1', null, 'idem-dept-1');
            $this->fail('同键不同内容应被拒绝');
        } catch (OrgException $error) {
            $this->assertSame(409, $error->status);
            $this->assertSame('IDEMPOTENCY_KEY_REUSED', $error->errorCode);
        }
        $this->assertSame(0, $this->rowsMatching("SELECT COUNT(*) FROM sand_system_dept WHERE name = '幂等部门另'"));

        try {
            self::$kernel->depts->create(['name' => '幂等坏键'], $actor, 'req-idem-bad', '127.0.0.1', null, 'bad key');
            $this->fail('不合规的幂等键应被拒绝');
        } catch (OrgException $error) {
            $this->assertSame(422, $error->status);
        }

        $postBody = ['name' => '幂等岗位'];
        $post = self::$kernel->posts->create($postBody, $actor, 'req-idem-p1', '127.0.0.1', null, 'idem-post-1');
        $postAgain = self::$kernel->posts->create($postBody, $actor, 'req-idem-p2', '127.0.0.1', null, 'idem-post-1');
        $this->assertSame($post['id'], $postAgain['id']);
        $this->assertSame(1, $this->rowsMatching("SELECT COUNT(*) FROM sand_system_post WHERE name = '幂等岗位'"));

        $roleBody = ['name' => '幂等角色'];
        $made = self::$kernel->roles->create($roleBody, $actor, 'req-idem-r1', '127.0.0.1', null, 'idem-role-1');
        $madeAgain = self::$kernel->roles->create($roleBody, $actor, 'req-idem-r2', '127.0.0.1', null, 'idem-role-1');
        $this->assertSame($made['id'], $madeAgain['id']);
        $this->assertSame(1, $this->rowsMatching("SELECT COUNT(*) FROM sand_system_role WHERE name = '幂等角色'"));

        $userBody = [
            'nickname' => '幂等用户',
            'phone' => '13700009101',
            'username' => 'idemuser',
            'password' => 'temp-pass-1',
            'dept_id' => $dept['id'],
            'role_ids' => [$role['id']],
        ];
        $user = self::$kernel->users->create($userBody, $actor, 'req-idem-u1', '127.0.0.1', null, 'idem-user-1');
        $userAgain = self::$kernel->users->create($userBody, $actor, 'req-idem-u2', '127.0.0.1', null, 'idem-user-1');
        $this->assertSame($user['id'], $userAgain['id']);
        $this->assertArrayNotHasKey('password', $userAgain);
        $this->assertSame(1, $this->rowsMatching("SELECT COUNT(*) FROM sand_system_user WHERE phone = '13700009101'"));
        // json/jsonb 列直取即为文本，无需方言 cast
        $stored = self::$conn->fetchOne("SELECT response FROM sand_system_idempotency_key WHERE " . self::quoteKeyColumn() . " = 'idem-user-1'");
        $this->assertIsString($stored);
        $this->assertStringNotContainsString('temp-pass-1', $stored);

        $typeBody = ['name' => '幂等选项组'];
        $type = self::$kernel->dicts->createType($typeBody, $actor, 'req-idem-t1', '127.0.0.1', null, 'idem-type-1');
        $typeAgain = self::$kernel->dicts->createType($typeBody, $actor, 'req-idem-t2', '127.0.0.1', null, 'idem-type-1');
        $this->assertSame($type['id'], $typeAgain['id']);
        $this->assertSame(1, $this->rowsMatching("SELECT COUNT(*) FROM sand_system_dict_type WHERE name = '幂等选项组'"));

        $itemBody = ['label' => '幂等选项'];
        $typeId = OrgSql::int($type['id']);
        $item = self::$kernel->dicts->createItem($typeId, $itemBody, $actor, 'req-idem-i1', '127.0.0.1', null, 'idem-item-1');
        $itemAgain = self::$kernel->dicts->createItem($typeId, $itemBody, $actor, 'req-idem-i2', '127.0.0.1', null, 'idem-item-1');
        $this->assertSame($item['id'], $itemAgain['id']);
        $this->assertSame($item['value'], $itemAgain['value']);
        $this->assertSame(1, $this->rowsMatching("SELECT COUNT(*) FROM sand_system_dict_item WHERE label = '幂等选项'"));
        $this->assertSame(6, $this->rowsMatching("SELECT COUNT(*) FROM sand_system_idempotency_key WHERE " . self::quoteKeyColumn() . " LIKE 'idem-%'"));
    }

    public function testScheduleInvalidReturns422BeforeWrite(): void
    {
        $http = new ScheduleHttp(self::$conn);
        $bad = $http->update('host.biz-a', ['schedule' => ['freq' => 'interval', 'interval' => 1]], 'req-sch');
        $this->assertSame(422, $bad['status']);
        $this->assertSame('TASK_SCHEDULE_INVALID', $bad['body']['code'] ?? null);
        $missing = $http->update('host.biz-a-missing', ['status' => 'disabled'], 'req-sch-2');
        $this->assertSame(404, $missing['status']);
        $this->assertSame('TASK_NOT_FOUND', $missing['body']['code'] ?? null);
    }

    public function testDictItemUsedFollowsReferences(): void
    {
        $type = self::$kernel->dicts->createType(['name' => '甲测引用组'], $this->actor, 'req-used-t', '127.0.0.1', null);
        $item = self::$kernel->dicts->createItem(OrgSql::int($type['id']), ['label' => '甲测引用项'], $this->actor, 'req-used-i', '127.0.0.1', null);
        $this->assertFalse($item['used']);
        self::$conn->executeStatement(
            'INSERT INTO sand_system_dict_item_ref (item_id, subject_type, subject_id) VALUES (?, ?, ?)',
            [OrgSql::int($item['id']), 'demo', 'row-1'],
        );
        $used = self::$kernel->dicts->updateItem(OrgSql::int($item['id']), ['label' => '甲测引用项'], $this->actor, 'req-used-i2', '127.0.0.1', null);
        $this->assertTrue($used['used']);
        self::$conn->executeStatement('DELETE FROM sand_system_dict_item_ref WHERE item_id = ?', [OrgSql::int($item['id'])]);
        self::$conn->executeStatement(
            'UPDATE sand_system_dict_type SET extension_key = ? WHERE id = ?',
            ['flow.group', OrgSql::int($type['id'])],
        );
        $unknown = self::$kernel->dicts->updateItem(OrgSql::int($item['id']), ['label' => '甲测引用项'], $this->actor, 'req-used-i3', '127.0.0.1', null);
        $this->assertNull($unknown['used']);
    }

    public function testRoleDeleteRequiresReplacementWhenUsed(): void
    {
        $dept = self::$kernel->depts->create(['name' => '甲测换角部门'], $this->actor, 'req-mv-d', '127.0.0.1', null);
        $role = self::$kernel->roles->create(['name' => '甲测在用角色'], $this->actor, 'req-mv-r', '127.0.0.1', null);
        $next = self::$kernel->roles->create(['name' => '甲测替换角色'], $this->actor, 'req-mv-n', '127.0.0.1', null);
        $user = self::$kernel->users->create([
            'nickname' => '甲测换角人',
            'phone' => '13700009021',
            'username' => 'moverole',
            'password' => 'temp-pass-1',
            'dept_id' => $dept['id'],
            'role_ids' => [$role['id']],
        ], $this->actor, 'req-mv-u', '127.0.0.1', null);
        $roleId = OrgSql::int($role['id']);
        $nextId = OrgSql::int($next['id']);
        try {
            self::$kernel->roles->remove($roleId, null, $this->actor, 'req-mv-x', '127.0.0.1', null);
            $this->fail('还有人在用时不传新角色应被拒绝');
        } catch (OrgException $error) {
            $this->assertSame(422, $error->status);
            $this->assertStringContainsString('还有 1 个人在用这个角色', $error->getMessage());
        }
        $this->assertSame(1, $this->rowsMatching("SELECT COUNT(*) FROM sand_system_role WHERE name = '甲测在用角色'"));
        $kept = self::$conn->fetchOne(
            'SELECT role_id FROM sand_system_user_role WHERE user_id = ?',
            [OrgSql::int($user['id'])],
        );
        $this->assertSame($roleId, OrgSql::int($kept));
        $removed = self::$kernel->roles->remove($roleId, $nextId, $this->actor, 'req-mv-ok', '127.0.0.1', null);
        $this->assertSame(1, $removed['moved_count']);
        $this->assertSame('甲测替换角色', $removed['replacement_role_name']);
        $this->assertSame(0, $this->rowsMatching("SELECT COUNT(*) FROM sand_system_role WHERE name = '甲测在用角色'"));
        $now = self::$conn->fetchOne(
            'SELECT role_id FROM sand_system_user_role WHERE user_id = ?',
            [OrgSql::int($user['id'])],
        );
        $this->assertSame($nextId, OrgSql::int($now));
        $empty = self::$kernel->roles->create(['name' => '甲测空角色'], $this->actor, 'req-mv-e', '127.0.0.1', null);
        $gone = self::$kernel->roles->remove(OrgSql::int($empty['id']), null, $this->actor, 'req-mv-e2', '127.0.0.1', null);
        $this->assertSame(0, $gone['moved_count']);
        $this->assertNull($gone['replacement_role_name']);
    }

    public function testCopyRoleReusesIdempotencyKey(): void
    {
        $owner = $this->ownerActor('13700009041', 'copyowner', '甲测复制人');
        $source = self::$kernel->roles->create(['name' => '甲测复制源'], $owner, 'req-cp-s', '127.0.0.1', null);
        $body = ['name' => '甲测副本'];
        $first = self::$kernel->roles->copy(OrgSql::int($source['id']), $body, $owner, 'req-cp-1', '127.0.0.1', null, 'idem-copy-1');
        $second = self::$kernel->roles->copy(OrgSql::int($source['id']), $body, $owner, 'req-cp-2', '127.0.0.1', null, 'idem-copy-1');
        $this->assertSame($first['id'], $second['id']);
        $this->assertSame(1, $this->rowsMatching("SELECT COUNT(*) FROM sand_system_role WHERE name = '甲测副本'"));
    }

    public function testScheduleSaveReturnsChineseName(): void
    {
        self::$conn->executeStatement(
            'INSERT INTO sand_system_schedule (code, enabled) VALUES (?, true)',
            ['host.log-cleanup'],
        );
        $http = new ScheduleHttp(self::$conn);
        $saved = $http->update('host.log-cleanup', ['status' => 'disabled'], 'req-sch-name');
        $this->assertSame(200, $saved['status']);
        $data = $saved['body']['data'] ?? null;
        $this->assertIsArray($data);
        $this->assertSame('日志清理', $data['name'] ?? null);
    }

    public function testUserExportWritesDownloadableFile(): void
    {
        $root = sys_get_temp_dir() . '/sandadmin-export-' . getmypid();
        $previous = getenv('SAND_FILE_ROOT');
        putenv('SAND_FILE_ROOT=' . $root);
        try {
            $owner = $this->ownerActor('13700009031', 'exportowner', '甲测导出人');
            $exported = self::$kernel->users->export([], $owner, 'req-exp', '127.0.0.1', null);
            $this->assertSame('succeeded', $exported['state']);
            // json/jsonb 列直取即为文本，无需方言 cast
            $raw = self::$conn->fetchOne(
                'SELECT result FROM sand_system_task_run WHERE public_id = ?',
                [$exported['task_id']],
            );
            $this->assertIsString($raw);
            $decoded = json_decode($raw, true);
            $this->assertIsArray($decoded);
            $now = new \DateTimeImmutable();
            $task = new TaskRun(
                $exported['task_id'],
                'user.export',
                TaskState::Succeeded,
                '已完成',
                100,
                ['file_id' => OrgSql::int($decoded['file_id'] ?? 0)],
                null,
                null,
                [],
                $owner->userId,
                null,
                0,
                null,
                null,
                $now,
                $now,
                $now,
                $now,
            );
            $artifact = (new StoredExportResolver(self::$conn))->resolve($task);
            $this->assertNotNull($artifact);
            $bytes = file_get_contents($artifact->path);
            $this->assertIsString($bytes);
            $this->assertStringContainsString('甲测导出人', $bytes);
            $this->assertStringNotContainsString('temp-pass-1', $bytes);
        } finally {
            if (is_string($previous) && $previous !== '') {
                putenv('SAND_FILE_ROOT=' . $previous);
            } else {
                putenv('SAND_FILE_ROOT');
            }
        }
    }

    public function testEnvironmentDoesNotTightenDevelopmentBuild(): void
    {
        $this->withPackageOpsEnabled(function (): void {
            $owner = $this->ownerActor('13700009051', 'pkgowner', '甲测安装人');
            putenv('APP_ENV=production');
            putenv('SAND_COMPILED=1');
            $ops = new PackageOps(self::$conn);
            $phar = $ops->upload('evil.phar', '{"code":"flow"}', $owner, 'req-pkg-phar');
            $this->assertSame(403, $phar['status']);
            $accepted = $ops->install('flow', $owner, 'req-pkg-prod');
            $this->assertSame(200, $accepted['status']);
            $this->assertSame(1, $this->rowsMatching("SELECT COUNT(*) FROM sand_system_lifecycle_request WHERE executor_id = 'package-ops'"));
        });
    }

    public function testPackageInstallAdvancesWithoutExecutingCode(): void
    {
        $root = sys_get_temp_dir() . '/sandadmin-export-' . getmypid();
        $previous = getenv('SAND_FILE_ROOT');
        putenv('SAND_FILE_ROOT=' . $root);
        try {
            $this->withPackageOpsEnabled(function (): void {
                $owner = $this->ownerActor('13700009061', 'pkgdev', '甲测开发装');
                $ops = new PackageOps(self::$conn);
                $compiled = $ops->upload('pack.json', '{"compiled":true,"code":"flow"}', $owner, 'req-pkg-c');
                $this->assertSame(403, $compiled['status']);
                $bad = $ops->upload('pack.json', 'not-json', $owner, 'req-pkg-b');
                $this->assertSame(422, $bad['status']);
                $accepted = $ops->install('flow', $owner, 'req-pkg-ok');
                $this->assertSame(200, $accepted['status']);
                $data = $accepted['body']['data'] ?? null;
                $this->assertIsArray($data);
                $requestId = $data['request_id'] ?? '';
                $this->assertIsString($requestId);
                for ($step = 0; $step < 4; $step++) {
                    $ops->advance($requestId);
                }
                $this->assertSame(1, $this->rowsMatching("SELECT COUNT(*) FROM sand_system_plugin WHERE code = 'flow' AND state = 'installed'"));
                $this->assertSame('1.0.0', self::$conn->fetchOne("SELECT version FROM sand_system_plugin WHERE code = 'flow'"));
                $writer = new PluginStateWriter(self::$conn);
                $writer->initializeAssemblyRelease('before-system-upgrade');
                self::$conn->executeStatement(
                    'UPDATE sand_system_plugin_runtime_state SET assembly_release_id = :release WHERE id = 1',
                    ['release' => 'stale-before-system-upgrade'],
                );
                $started = $ops->startUpdate($owner, 'req-up');
                $this->assertSame(200, $started['status']);
                $update = $started['body']['data'] ?? null;
                $this->assertIsArray($update);
                $updateId = $update['request_id'] ?? '';
                $this->assertIsString($updateId);
                $seen = [];
                for ($step = 0; $step < 6; $step++) {
                    $ops->advance($updateId);
                    $key = self::$conn->fetchOne(
                        'SELECT stage_key FROM sand_system_lifecycle_request WHERE public_id = ?',
                        [$updateId],
                    );
                    if (is_string($key)) {
                        $seen[$key] = true;
                    }
                }
                foreach (['check', 'backup', 'download', 'switch', 'verify'] as $stage) {
                    $this->assertArrayHasKey($stage, $seen);
                }
                $state = self::$conn->fetchOne(
                    'SELECT state FROM sand_system_lifecycle_request WHERE public_id = ?',
                    [$updateId],
                );
                $this->assertSame('succeeded', $state);
                $this->assertSame(
                    PluginAssemblyInitializer::executionCatalog()->releaseId(),
                    (new PluginStateWriter(self::$conn))->currentAssemblyRelease(),
                    '系统升级完成后必须把当前完整装配发布为活动代次',
                );
            });
        } finally {
            if (is_string($previous) && $previous !== '') {
                putenv('SAND_FILE_ROOT=' . $previous);
            } else {
                putenv('SAND_FILE_ROOT');
            }
        }
    }

    public function testReinstallKeepsPluginExtension(): void
    {
        $this->withPackageOpsEnabled(function (): void {
            self::$conn->executeStatement("DELETE FROM sand_system_lifecycle_request WHERE target_code = 'flow'");
            self::$conn->executeStatement("DELETE FROM sand_system_plugin_extension WHERE plugin_code = 'flow'");
            self::$conn->executeStatement("DELETE FROM sand_system_plugin WHERE code = 'flow'");
            $owner = $this->ownerActor('13700009071', 'pkgkeep', '甲测重装人');
            $ops = new PackageOps(self::$conn);
            $accepted = $ops->install('flow', $owner, 'req-pkg-keep');
            $this->assertSame(200, $accepted['status']);
            $data = $accepted['body']['data'] ?? null;
            $this->assertIsArray($data);
            $requestId = $data['request_id'] ?? '';
            $this->assertIsString($requestId);
            $this->finishPackageRequest($ops, $requestId);
            $pluginId = self::$conn->fetchOne("SELECT id FROM sand_system_plugin WHERE code = 'flow' AND state = 'installed'");
            $this->assertNotFalse($pluginId);
            self::$conn->executeStatement(
                "INSERT INTO sand_system_plugin_extension (plugin_code, kind, extension_key, enabled, sort)"
                . " VALUES ('flow', 'workbench_card', 'flow.pending', false, 3)",
            );
            $removed = $ops->uninstall('flow', false, $owner, 'req-pkg-off');
            $this->assertSame(200, $removed['status']);
            $off = $removed['body']['data'] ?? null;
            $this->assertIsArray($off);
            $offId = $off['request_id'] ?? '';
            $this->assertIsString($offId);
            $this->finishPackageRequest($ops, $offId);
            $this->assertSame('uninstalled', self::$conn->fetchOne("SELECT state FROM sand_system_plugin WHERE id = ?", [$pluginId]));
            $again = $ops->install('flow', $owner, 'req-pkg-back');
            $this->assertSame(200, $again['status']);
            $back = $again['body']['data'] ?? null;
            $this->assertIsArray($back);
            $backId = $back['request_id'] ?? '';
            $this->assertIsString($backId);
            $this->finishPackageRequest($ops, $backId);
            $this->assertSame($pluginId, self::$conn->fetchOne("SELECT id FROM sand_system_plugin WHERE code = 'flow' AND state = 'installed'"));
            $this->assertSame(1, $this->rowsMatching(
                "SELECT COUNT(*) FROM sand_system_plugin_extension WHERE plugin_code = 'flow' AND extension_key = 'flow.pending' AND enabled = false AND sort = 3",
            ));
        });
    }

    public function testUninstallWithoutPurgeSuspendsResidueAndReinstallResumes(): void
    {
        $this->withPackageOpsEnabled(function (): void {
            $owner = $this->ownerActor('13700009072', 'pkgsusp', '甲测停用人');
            $ops = new PackageOps(self::$conn);
            $accepted = $ops->install('flow', $owner, 'req-pkg-sus');
            $this->assertSame(200, $accepted['status']);
            $data = $accepted['body']['data'] ?? null;
            $this->assertIsArray($data);
            $requestId = $data['request_id'] ?? '';
            $this->assertIsString($requestId);
            $this->finishPackageRequest($ops, $requestId);
            self::$conn->executeStatement(
                "INSERT INTO sand_system_plugin_extension (plugin_code, kind, extension_key, enabled, sort)"
                . " VALUES ('flow', 'workbench_card', 'flow.pending', false, 3)",
            );
            self::$conn->executeStatement(
                "INSERT INTO sand_system_schedule (code, plugin_code, enabled, next_run_time)"
                . " VALUES ('flow.tick', 'flow', true, CURRENT_TIMESTAMP)",
            );
            $removed = $ops->uninstall('flow', false, $owner, 'req-pkg-sus-off');
            $this->assertSame(200, $removed['status']);
            $off = $removed['body']['data'] ?? null;
            $this->assertIsArray($off);
            $offId = $off['request_id'] ?? '';
            $this->assertIsString($offId);
            $this->finishPackageRequest($ops, $offId);
            $this->assertSame(1, $this->rowsMatching(
                "SELECT COUNT(*) FROM sand_system_plugin_extension WHERE plugin_code = 'flow' AND suspend_time IS NOT NULL",
            ));
            $this->assertSame(1, $this->rowsMatching(
                "SELECT COUNT(*) FROM sand_system_schedule WHERE code = 'flow.tick' AND suspend_time IS NOT NULL",
            ));
            $again = $ops->install('flow', $owner, 'req-pkg-sus-back');
            $this->assertSame(200, $again['status']);
            $back = $again['body']['data'] ?? null;
            $this->assertIsArray($back);
            $backId = $back['request_id'] ?? '';
            $this->assertIsString($backId);
            $this->finishPackageRequest($ops, $backId);
            $this->assertSame(1, $this->rowsMatching(
                "SELECT COUNT(*) FROM sand_system_plugin_extension WHERE plugin_code = 'flow' AND suspend_time IS NULL",
            ));
            $this->assertSame(1, $this->rowsMatching(
                "SELECT COUNT(*) FROM sand_system_schedule WHERE code = 'flow.tick' AND suspend_time IS NULL",
            ));
        });
    }

    private function finishPackageRequest(PackageOps $ops, string $requestId): void
    {
        for ($step = 0; $step < 6; $step++) {
            $ops->advance($requestId);
            $state = self::$conn->fetchOne(
                'SELECT state FROM sand_system_lifecycle_request WHERE public_id = ?',
                [$requestId],
            );
            if ($state === 'succeeded') {
                return;
            }
        }
        $this->fail('生命周期没有完成');
    }

    private function ownerActor(string $phone, string $username, string $nickname): OrgActor
    {
        $dept = self::$kernel->depts->create(['name' => '甲测' . $username], $this->actor, 'req-' . $username . '-d', '127.0.0.1', null);
        $role = self::$kernel->roles->create(['name' => '甲测' . $username], $this->actor, 'req-' . $username . '-r', '127.0.0.1', null);
        $user = self::$kernel->users->create([
            'nickname' => $nickname,
            'phone' => $phone,
            'username' => $username,
            'password' => 'temp-pass-1',
            'dept_id' => $dept['id'],
            'role_ids' => [$role['id']],
        ], $this->actor, 'req-' . $username . '-u', '127.0.0.1', null);

        $ownerId = OrgSql::int($user['id']);
        $sessionId = $this->addSudoSession($ownerId);

        return new OrgActor($ownerId, $nickname, null, true, ['*'], $sessionId);
    }

    private function newSudoActor(string $username, string $phone, string $nickname): OrgActor
    {
        self::$conn->insert('sand_system_dept', [
            'name' => '根操作者部门',
            'status' => 1,
        ]);
        $deptId = (int) self::$conn->lastInsertId();
        self::$conn->insert('sand_system_user', [
            'username' => $username,
            'phone' => $phone,
            'nickname' => $nickname,
            'password_hash' => password_hash('temp-pass-1', PASSWORD_ARGON2ID),
            'dept_id' => $deptId,
            'is_super' => true,
            'is_admin' => true,
            'status' => 1,
        ]);
        $userId = (int) self::$conn->lastInsertId();
        $sessionId = $this->addSudoSession($userId);

        return new OrgActor($userId, $nickname, $deptId, true, ['*'], $sessionId);
    }

    /** @param list<string> $permissions */
    private function newLimitedSudoActor(string $username, string $phone, string $nickname, array $permissions): OrgActor
    {
        self::$conn->insert('sand_system_role', [
            'name' => '授权范围' . $username,
            'code' => 'scope_' . $username,
            'data_scope' => 'all',
            'status' => 1,
        ]);
        $visibilityRoleId = (int) self::$conn->lastInsertId();
        self::$conn->insert('sand_system_user', [
            'username' => $username,
            'phone' => $phone,
            'nickname' => $nickname,
            'password_hash' => password_hash('temp-pass-1', PASSWORD_ARGON2ID),
            'dept_id' => $this->actor->deptId,
            'is_super' => 0,
            'is_admin' => 1,
            'status' => 1,
        ]);
        $userId = (int) self::$conn->lastInsertId();
        self::$conn->insert('sand_system_user_role', [
            'user_id' => $userId,
            'role_id' => $visibilityRoleId,
        ]);
        $sessionId = $this->addSudoSession($userId);

        return new OrgActor($userId, $nickname, $this->actor->deptId, false, $permissions, $sessionId);
    }

    private function addSudoSession(int $userId): int
    {
        self::$conn->insert('sand_system_session', [
            'user_id' => $userId,
            'token_hash' => hash('sha256', bin2hex(random_bytes(32))),
            'auth_method' => 'password',
            'ip' => '127.0.0.1',
            'expire_time' => gmdate('Y-m-d H:i:s', time() + 86400),
            'sudo_until_time' => gmdate('Y-m-d H:i:s', time() + 600),
        ]);

        return (int) self::$conn->lastInsertId();
    }

    /** @param callable(): void $work */
    private function withPackageOpsEnabled(callable $work): void
    {
        $saved = [
            'APP_ENV' => getenv('APP_ENV'),
            'SAND_COMPILED' => getenv('SAND_COMPILED'),
            'SAND_PACKAGE_OPS' => getenv('SAND_PACKAGE_OPS'),
        ];
        putenv('SAND_PACKAGE_OPS=1');
        try {
            $work();
        } finally {
            foreach ($saved as $name => $value) {
                if (is_string($value) && $value !== '') {
                    putenv($name . '=' . $value);
                } else {
                    putenv($name);
                }
            }
        }
    }

    private function rowsMatching(string $sql): int
    {
        return OrgSql::int(self::$conn->fetchOne($sql));
    }

    /** key 是 MySQL 保留字，裸写 SQL 里的列引用必须按方言加引号。 */
    private static function quoteKeyColumn(): string
    {
        return self::$dialect->identifier('key');
    }

    private static function wipe(): void
    {
        self::$conn->executeStatement("DELETE FROM sand_system_lifecycle_request WHERE executor_id = 'package-ops' OR target_code IN ('flow', 'host')");
        self::$conn->executeStatement("DELETE FROM sand_system_task_run WHERE created_by IN (SELECT id FROM sand_system_user WHERE phone LIKE '13700009%')");
        self::$conn->executeStatement("DELETE FROM sand_system_file WHERE uploader_id IN (SELECT id FROM sand_system_user WHERE phone LIKE '13700009%')");
        self::$conn->executeStatement("DELETE FROM sand_system_plugin WHERE code = 'flow'");
        self::$conn->executeStatement("DELETE FROM sand_system_setting WHERE " . self::quoteKeyColumn() . " = 'host.version'");
        self::$conn->executeStatement("DELETE FROM sand_system_schedule WHERE code = 'host.log-cleanup'");
        self::$conn->executeStatement("DELETE FROM sand_system_idempotency_key WHERE " . self::quoteKeyColumn() . " LIKE 'idem-%'");
        self::$conn->executeStatement("DELETE FROM sand_system_user WHERE phone LIKE '13700009%'");
        self::$conn->executeStatement("DELETE FROM sand_system_role WHERE name LIKE '甲测%' OR name LIKE '幂等%'");
        self::$conn->executeStatement("DELETE FROM sand_system_post WHERE name LIKE '甲测%' OR name LIKE '幂等%'");
        self::$conn->executeStatement("DELETE FROM sand_system_dept WHERE name LIKE '甲测%' OR name LIKE '幂等%' OR name = '根操作者部门'");
        self::$conn->executeStatement("DELETE FROM sand_system_dict_type WHERE name LIKE '甲测%' OR name LIKE '幂等%'");
        self::$conn->executeStatement("DELETE FROM sand_system_schedule WHERE code LIKE 'host.biz-a%'");
        self::$conn->executeStatement("DELETE FROM sand_system_audit_log WHERE actor_name = '测试账号' OR actor_name = '幂等操作人'");
    }
}
