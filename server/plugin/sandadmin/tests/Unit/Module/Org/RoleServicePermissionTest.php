<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Org;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\Authenticator;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Http\SessionPrincipalProvider;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgIdempotency;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Org\RoleService;
use Sandadmin\Tests\Support\OrderProbeConnection;
use support\Request;

final class CompetingSaveConnection extends Connection
{
    private ?\Closure $beforeTransactionHook = null;

    /** @param \Closure(Connection): void $hook */
    public function beforeNextTransaction(\Closure $hook): void
    {
        $this->beforeTransactionHook = $hook;
    }

    public function beginTransaction(): void
    {
        $hook = $this->beforeTransactionHook;
        if ($hook !== null) {
            $this->beforeTransactionHook = null;
            $hook($this);
        }
        parent::beginTransaction();
    }
}

/** 角色授权目录与兼容期存量权限：sqlite 内存库只验证服务逻辑，不替代双库集成测试。 */
final class RoleServicePermissionTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = $this->newConnection(Connection::class);
        $this->createSchema($this->connection);
    }

    /** @param class-string<Connection> $wrapperClass */
    private function newConnection(string $wrapperClass): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'serverVersion' => '17', 'wrapperClass' => $wrapperClass]);
    }

    private function createSchema(Connection $connection): void
    {
        $connection->executeStatement(
            'CREATE TABLE sand_system_role ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' name VARCHAR(20) NOT NULL,'
            . ' remark VARCHAR(100) NULL,'
            . ' code VARCHAR(64) NULL,'
            . ' is_system BOOLEAN NOT NULL DEFAULT 0,'
            . ' is_super BOOLEAN NOT NULL DEFAULT 0,'
            . ' status INTEGER NOT NULL DEFAULT 1,'
            . ' data_scope VARCHAR(32) NOT NULL DEFAULT \'self\','
            . ' authz_version INTEGER NOT NULL DEFAULT 1,'
            . ' created_by INTEGER NULL,'
            . ' updated_by INTEGER NULL,'
            . ' update_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)',
        );
        $connection->executeStatement('CREATE TABLE sand_system_role_permission (role_id INTEGER NOT NULL, permission_code VARCHAR(128) NOT NULL)');
        $connection->executeStatement('CREATE TABLE sand_system_role_dept (role_id INTEGER NOT NULL, dept_id INTEGER NOT NULL)');
        $connection->executeStatement('CREATE TABLE sand_system_dept (id INTEGER PRIMARY KEY AUTOINCREMENT, parent_id INTEGER NULL)');
        $connection->executeStatement('CREATE TABLE sand_system_user_role (user_id INTEGER NOT NULL, role_id INTEGER NOT NULL)');
        $connection->executeStatement('CREATE TABLE sand_system_user (id INTEGER PRIMARY KEY AUTOINCREMENT, username VARCHAR(32) NULL, phone VARCHAR(20) NULL, nickname VARCHAR(20) NOT NULL DEFAULT \'\', email VARCHAR(64) NULL, avatar_file_id INTEGER NULL, dept_id INTEGER NULL, post_id INTEGER NULL, delete_time DATETIME NULL, authz_version INTEGER NOT NULL DEFAULT 1, update_time DATETIME NULL, is_super BOOLEAN NOT NULL DEFAULT 0, is_admin BOOLEAN NOT NULL DEFAULT 0, must_change_password BOOLEAN NOT NULL DEFAULT 0, last_login_time DATETIME NULL, create_time DATETIME NULL, password_changed_time DATETIME NULL, status INTEGER NOT NULL DEFAULT 1)');
        $connection->executeStatement('CREATE TABLE sand_system_session (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, revoked_time DATETIME NULL, revoked_reason VARCHAR(32) NULL, sudo_until_time DATETIME NULL)');
        $connection->executeStatement(
            'CREATE TABLE sand_system_audit_log ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' actor_type VARCHAR(8) NOT NULL,'
            . ' actor_id INTEGER NULL,'
            . ' actor_name VARCHAR(20) NOT NULL,'
            . ' module VARCHAR(64) NOT NULL,'
            . ' action VARCHAR(96) NOT NULL,'
            . ' action_text VARCHAR(255) NOT NULL,'
            . ' target_type VARCHAR(64) NOT NULL,'
            . ' target_id VARCHAR(64) NOT NULL,'
            . ' target_label VARCHAR(128) NOT NULL,'
            . ' succeeded BOOLEAN NOT NULL,'
            . ' changes TEXT NULL,'
            . ' ip VARCHAR(64) NULL,'
            . ' location VARCHAR(64) NOT NULL,'
            . ' device_label VARCHAR(64) NOT NULL,'
            . ' request_id VARCHAR(64) NOT NULL,'
            . ' create_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)',
        );
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testPermissionTreeHasNoHostAiEntries(): void
    {
        foreach ($this->service()->permissionTree()['items'] as $group) {
            self::assertContains($group['group_key'], ['org', 'system', 'data']);
            $menus = $group['menus'] ?? null;
            self::assertIsArray($menus);
            foreach ($menus as $menu) {
                self::assertIsArray($menu);
                $menuKey = $menu['menu_key'] ?? null;
                self::assertIsString($menuKey);
                self::assertStringStartsWith('system:', $menuKey);
                $actions = $menu['actions'] ?? null;
                self::assertIsArray($actions);
                foreach ($actions as $action) {
                    self::assertIsArray($action);
                    $code = $action['code'] ?? null;
                    self::assertIsString($code);
                    self::assertStringStartsWith('system:', $code);
                }
            }
        }
    }

    public function testSavePermissionsKeepsLegacyPluginGrants(): void
    {
        $roleId = $this->addRole('兼容授权角色');
        $this->connection->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => 'legacy_provider:page:read']);
        $this->connection->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => 'sand_old:page:read']);

        $this->service()->savePermissions($roleId, [
            'data_scope' => 'self',
            'permission_codes' => [PermissionRegistry::USER_INDEX],
            'base_version' => 1,
        ], $this->actor(), 'req-save-legacy-permissions', '127.0.0.1', 'phpunit');

        self::assertSame(
            ['legacy_provider:page:read', 'sand_old:page:read', PermissionRegistry::USER_INDEX],
            $this->connection->fetchFirstColumn(
                'SELECT permission_code FROM sand_system_role_permission WHERE role_id = ? ORDER BY permission_code',
                [$roleId],
            ),
        );
    }

    public function testSavePermissionsAcceptsAlreadyHeldLegacyGrantFromLegacyClient(): void
    {
        $roleId = $this->addRole('旧客户端角色');
        $this->connection->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => 'sand_old:page:read']);

        $this->service()->savePermissions($roleId, [
            'data_scope' => 'self',
            'permission_codes' => [PermissionRegistry::USER_INDEX, 'sand_old:page:read'],
            'base_version' => 1,
        ], $this->actor(), 'req-save-held-legacy', '127.0.0.1', 'phpunit');

        self::assertSame(
            ['sand_old:page:read', PermissionRegistry::USER_INDEX],
            $this->connection->fetchFirstColumn(
                'SELECT permission_code FROM sand_system_role_permission WHERE role_id = ? ORDER BY permission_code',
                [$roleId],
            ),
        );
    }

    public function testSavePermissionsRejectsUnknownLegacyGrantNotAlreadyHeld(): void
    {
        $roleId = $this->addRole('新增旧码角色');

        try {
            $this->service()->savePermissions($roleId, [
                'data_scope' => 'self',
                'permission_codes' => ['sand_old:page:write'],
                'base_version' => 1,
            ], $this->actor(), 'req-save-unknown-legacy', '127.0.0.1', 'phpunit');
            self::fail('权限树外且角色原本没有的旧权限不能新增');
        } catch (OrgException $error) {
            self::assertSame(422, $error->status);
            self::assertSame('VALIDATION_FAILED', $error->errorCode);
        }
    }

    public function testSavePermissionsValidatesUnknownGrantBeforeActorPermissionCheck(): void
    {
        $roleId = $this->addRole('未知授权角色');
        $limitedActor = new OrgActor(0, '受限管理员', null, false, [PermissionRegistry::ROLE_PERMISSION_UPDATE]);

        try {
            $this->service()->savePermissions($roleId, [
                'data_scope' => 'self',
                'permission_codes' => ['sand_old:page:write'],
                'base_version' => 1,
            ], $limitedActor, 'req-save-unknown-before-authz', '127.0.0.1', 'phpunit');
            self::fail('未知权限应先按输入错误拒绝');
        } catch (OrgException $error) {
            self::assertSame(422, $error->status);
            self::assertSame('VALIDATION_FAILED', $error->errorCode);
        }
    }

    public function testSavePermissionsRevokesHiddenHostGrantAndKeepsPluginGrant(): void
    {
        $roleId = $this->addRole('清理文件角色');
        $this->connection->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => PermissionRegistry::FILE_CLEANUP]);
        $this->connection->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => 'sand_old:page:read']);
        $this->connection->insert('sand_system_user', ['id' => 7]);
        $this->connection->insert('sand_system_user_role', ['user_id' => 7, 'role_id' => $roleId]);
        $this->connection->insert('sand_system_session', ['user_id' => 7]);
        self::assertTrue($this->login(7)->can(PermissionRegistry::FILE_CLEANUP));

        $this->service()->savePermissions($roleId, [
            'data_scope' => 'self',
            'permission_codes' => [],
            'base_version' => 1,
        ], $this->actor(), 'req-revoke-hidden-host', '127.0.0.1', 'phpunit');

        self::assertNotNull($this->connection->fetchOne('SELECT revoked_time FROM sand_system_session WHERE user_id = 7'));
        self::assertEquals(2, $this->connection->fetchOne('SELECT authz_version FROM sand_system_user WHERE id = 7'));
        $actor = $this->login(7);
        self::assertFalse($actor->can(PermissionRegistry::FILE_CLEANUP));
        self::assertTrue($actor->can('sand_old:page:read'));
    }

    public function testSavePermissionsRejectsExplicitHiddenHostGrantOutsideActorPermissions(): void
    {
        $roleId = $this->addRole('隐藏授权角色');
        $this->connection->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => PermissionRegistry::FILE_CLEANUP]);
        $limitedActor = new OrgActor(0, '受限管理员', null, false, [PermissionRegistry::ROLE_PERMISSION_UPDATE]);

        try {
            $this->service()->savePermissions($roleId, [
                'data_scope' => 'self',
                'permission_codes' => [PermissionRegistry::FILE_CLEANUP],
                'base_version' => 1,
            ], $limitedActor, 'req-save-hidden-denied', '127.0.0.1', 'phpunit');
            self::fail('操作人没有的树外宿主权限不能靠显式提交保留');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }

        $audit = $this->connection->fetchAssociative(
            'SELECT action_text FROM sand_system_audit_log WHERE request_id = ?',
            ['req-save-hidden-denied'],
        );
        self::assertIsArray($audit);
        self::assertSame('拒绝了角色隐藏授权角色的越级权限保存', $audit['action_text']);
    }

    public function testSavePermissionsAuditsOverreachBeforeStaleConflict(): void
    {
        $roleId = $this->addRole('过期授权角色');
        $this->connection->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => PermissionRegistry::FILE_CLEANUP]);
        $this->connection->executeStatement('UPDATE sand_system_role SET authz_version = 2 WHERE id = ?', [$roleId]);
        $limitedActor = new OrgActor(0, '受限管理员', null, false, [PermissionRegistry::ROLE_PERMISSION_UPDATE]);

        try {
            $this->service()->savePermissions($roleId, [
                'data_scope' => 'self',
                'permission_codes' => [PermissionRegistry::FILE_CLEANUP],
                'base_version' => 1,
            ], $limitedActor, 'req-save-stale-denied', '127.0.0.1', 'phpunit');
            self::fail('越级权限即使版本过期也必须先按越级拒绝');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }

        $audit = $this->connection->fetchAssociative(
            'SELECT action_text FROM sand_system_audit_log WHERE request_id = ?',
            ['req-save-stale-denied'],
        );
        self::assertIsArray($audit);
        self::assertSame('拒绝了角色过期授权角色的越级权限保存', $audit['action_text']);
        self::assertEquals(2, $this->connection->fetchOne('SELECT authz_version FROM sand_system_role WHERE id = ?', [$roleId]));
    }

    public function testSavePermissionsRejectsProposedScopeOutsideActorAuthority(): void
    {
        $roleId = $this->addRole('数据范围角色');
        $limitedActor = new OrgActor(0, '受限管理员', null, false, [
            PermissionRegistry::ROLE_PERMISSION_UPDATE,
            PermissionRegistry::USER_INDEX,
        ]);

        try {
            $this->service()->savePermissions($roleId, [
                'data_scope' => 'all',
                'permission_codes' => [PermissionRegistry::USER_INDEX],
                'base_version' => 1,
            ], $limitedActor, 'req-save-scope-denied', '127.0.0.1', 'phpunit');
            self::fail('操作人没有 all 数据范围时不能把角色扩到 all');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
    }

    public function testSavePermissionsRejectsCurrentScopeOutsideActorAuthorityEvenWhenNarrowing(): void
    {
        $roleId = $this->addRole('高范围角色');
        $this->connection->executeStatement('UPDATE sand_system_role SET data_scope = \'all\' WHERE id = ?', [$roleId]);
        $limitedActor = new OrgActor(0, '受限管理员', null, false, [
            PermissionRegistry::ROLE_PERMISSION_UPDATE,
            PermissionRegistry::USER_INDEX,
        ]);

        try {
            $this->service()->savePermissions($roleId, [
                'data_scope' => 'self',
                'permission_codes' => [PermissionRegistry::USER_INDEX],
                'base_version' => 1,
            ], $limitedActor, 'req-save-current-scope-denied', '127.0.0.1', 'phpunit');
            self::fail('目标当前范围超出操作人边界时，即使收窄也不能改写');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
    }

    public function testSavePermissionsChecksCustomScopeAgainstActorDeptTree(): void
    {
        $this->connection->insert('sand_system_dept', ['parent_id' => null]);
        $rootDeptId = (int) $this->connection->lastInsertId();
        $this->connection->insert('sand_system_dept', ['parent_id' => $rootDeptId]);
        $childDeptId = (int) $this->connection->lastInsertId();
        $this->connection->insert('sand_system_dept', ['parent_id' => null]);
        $outsideDeptId = (int) $this->connection->lastInsertId();

        $roleId = $this->addRole('部门树内角色');
        $this->connection->insert('sand_system_role', [
            'name' => '部门树管理员',
            'data_scope' => 'dept_and_child',
        ]);
        $leadRoleId = (int) $this->connection->lastInsertId();
        $this->connection->insert('sand_system_user', ['dept_id' => $rootDeptId]);
        $leadId = (int) $this->connection->lastInsertId();
        $this->connection->insert('sand_system_user_role', ['user_id' => $leadId, 'role_id' => $leadRoleId]);
        $this->connection->insert('sand_system_session', [
            'user_id' => $leadId,
            'sudo_until_time' => gmdate('Y-m-d H:i:s', time() + 600),
        ]);
        $actor = new OrgActor(
            $leadId,
            '范围管理员',
            $rootDeptId,
            false,
            [PermissionRegistry::ROLE_PERMISSION_UPDATE],
            (int) $this->connection->lastInsertId(),
        );

        $saved = $this->service()->savePermissions($roleId, [
            'data_scope' => 'custom',
            'dept_ids' => [$childDeptId],
            'permission_codes' => [],
            'base_version' => 1,
        ], $actor, 'req-save-scope-in-tree', '127.0.0.1', 'phpunit');
        self::assertSame(0, $saved['affected_users']);

        $this->connection->insert('sand_system_user', ['dept_id' => $outsideDeptId]);
        $outsideUserId = (int) $this->connection->lastInsertId();
        $this->connection->insert('sand_system_user_role', ['user_id' => $outsideUserId, 'role_id' => $roleId]);
        try {
            $this->service()->savePermissions($roleId, [
                'data_scope' => 'dept_and_child',
                'permission_codes' => [],
                'base_version' => 2,
            ], $actor, 'req-save-scope-outside-holder', '127.0.0.1', 'phpunit');
            self::fail('角色已有范围外持有人时不能扩到部门树');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
    }

    public function testRemoveIgnoresUnaffectedReplacementHoldersOutsideActorDeptTree(): void
    {
        $this->connection->insert('sand_system_dept', ['parent_id' => null]);
        $rootDeptId = (int) $this->connection->lastInsertId();
        $this->connection->insert('sand_system_dept', ['parent_id' => null]);
        $outsideDeptId = (int) $this->connection->lastInsertId();

        $oldRoleId = $this->addRole('待删除角色');
        $this->connection->insert('sand_system_role', [
            'name' => '共用替班角色',
            'data_scope' => 'dept_and_child',
        ]);
        $replacementRoleId = (int) $this->connection->lastInsertId();
        $this->connection->insert('sand_system_role', [
            'name' => '部门树管理员',
            'data_scope' => 'dept_and_child',
        ]);
        $leadRoleId = (int) $this->connection->lastInsertId();

        $this->connection->insert('sand_system_user', ['dept_id' => $rootDeptId, 'nickname' => '范围内管理员']);
        $leadId = (int) $this->connection->lastInsertId();
        $this->connection->insert('sand_system_user_role', ['user_id' => $leadId, 'role_id' => $leadRoleId]);
        $this->connection->insert('sand_system_user', ['dept_id' => $rootDeptId, 'nickname' => '待移成员']);
        $movingUserId = (int) $this->connection->lastInsertId();
        $this->connection->insert('sand_system_user_role', ['user_id' => $movingUserId, 'role_id' => $oldRoleId]);
        $this->connection->insert('sand_system_user', ['dept_id' => $outsideDeptId, 'nickname' => '范围外既有成员']);
        $outsideUserId = (int) $this->connection->lastInsertId();
        $this->connection->insert('sand_system_user_role', ['user_id' => $outsideUserId, 'role_id' => $replacementRoleId]);

        $actor = new OrgActor($leadId, '范围管理员', $rootDeptId, false, [PermissionRegistry::ROLE_DELETE]);
        $removed = $this->service()->remove($oldRoleId, $replacementRoleId, $actor, 'req-remove-shared-replacement', '127.0.0.1', 'phpunit');

        self::assertSame(1, $removed['moved_count']);
        self::assertSame(1, OrgSql::int($this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_user_role WHERE user_id = ? AND role_id = ?',
            [$movingUserId, $replacementRoleId],
        )));
        self::assertSame(1, OrgSql::int($this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_user_role WHERE user_id = ? AND role_id = ?',
            [$outsideUserId, $replacementRoleId],
        )));
    }

    public function testRemoveWithAdminTierReplacementRequiresActiveSudo(): void
    {
        $oldRoleId = $this->addRole('待删普通角色');
        $replacementRoleId = $this->addRole('高危替换角色');
        $this->connection->insert('sand_system_role_permission', [
            'role_id' => $replacementRoleId,
            'permission_code' => PermissionRegistry::USER_CREATE,
        ]);
        $this->connection->insert('sand_system_user', ['nickname' => '待移成员']);
        $userId = (int) $this->connection->lastInsertId();
        $this->connection->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $oldRoleId]);

        try {
            $this->service()->remove($oldRoleId, $replacementRoleId, new OrgActor(0, '未二次验证超管', null, true, ['*']), 'req-replace-admin', '127.0.0.1', 'phpunit');
            self::fail('换成高危角色必须先完成二次验证');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
            self::assertSame('SUDO_REQUIRED', $error->errorCode);
        }
        self::assertSame($oldRoleId, OrgSql::int($this->connection->fetchOne('SELECT role_id FROM sand_system_user_role WHERE user_id = ?', [$userId])));

        $this->service()->remove($oldRoleId, $replacementRoleId, $this->actor(), 'req-replace-admin-ok', '127.0.0.1', 'phpunit');
        self::assertSame(1, OrgSql::int($this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_user_role WHERE user_id = ? AND role_id = ?',
            [$userId, $replacementRoleId],
        )));
    }

    public function testSavePermissionsRequiresActiveSudo(): void
    {
        $roleId = $this->addRole('高危授权角色');
        $actor = new OrgActor(0, '未二次验证超管', null, true, ['*']);

        try {
            $this->service()->savePermissions($roleId, [
                'data_scope' => 'self',
                'permission_codes' => [PermissionRegistry::USER_INDEX],
                'base_version' => 1,
            ], $actor, 'req-save-sudo-required', '127.0.0.1', 'phpunit');
            self::fail('角色权限变更必须先完成二次验证');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
            self::assertSame('SUDO_REQUIRED', $error->errorCode);
        }

        self::assertSame([], $this->connection->fetchFirstColumn(
            'SELECT permission_code FROM sand_system_role_permission WHERE role_id = ?',
            [$roleId],
        ));
        self::assertEquals(1, $this->connection->fetchOne('SELECT authz_version FROM sand_system_role WHERE id = ?', [$roleId]));
    }

    public function testSavePermissionsRejectsConcurrentOverwriteWithoutRestoringRevokedLegacyGrant(): void
    {
        $this->connection->close();
        $connection = $this->newConnection(CompetingSaveConnection::class);
        self::assertInstanceOf(CompetingSaveConnection::class, $connection);
        $this->connection = $connection;
        $this->createSchema($connection);
        $roleId = $this->addRole('并发授权角色');
        $this->connection->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => 'sand_old:page:read']);
        $connection->beforeNextTransaction(static function (Connection $writer) use ($roleId): void {
            $writer->executeStatement('UPDATE sand_system_role SET authz_version = authz_version + 1 WHERE id = ?', [$roleId]);
            $writer->executeStatement('DELETE FROM sand_system_role_permission WHERE role_id = ?', [$roleId]);
        });

        try {
            $this->service()->savePermissions($roleId, [
                'data_scope' => 'self',
                'permission_codes' => [PermissionRegistry::USER_INDEX],
                'base_version' => 1,
            ], $this->actor(), 'req-save-concurrent-stale', '127.0.0.1', 'phpunit');
            self::fail('并发撤销后的旧版本保存必须拒绝');
        } catch (OrgException $error) {
            self::assertSame(409, $error->status);
            self::assertSame('STALE_VERSION', $error->errorCode);
        }

        self::assertSame(
            [],
            $this->connection->fetchFirstColumn('SELECT permission_code FROM sand_system_role_permission WHERE role_id = ?', [$roleId]),
        );
        self::assertEquals(2, $this->connection->fetchOne('SELECT authz_version FROM sand_system_role WHERE id = ?', [$roleId]));
    }

    public function testCopyLocksActiveSupersBeforeSourceRole(): void
    {
        $this->connection->close();
        $connection = $this->newConnection(OrderProbeConnection::class);
        self::assertInstanceOf(OrderProbeConnection::class, $connection);
        $this->connection = $connection;
        $this->createSchema($connection);
        $sourceRoleId = $this->addRole('复制顺序源角色');

        $this->service()->copy($sourceRoleId, ['name' => '复制顺序角色'], $this->actor(), 'req-copy-lock-order', '127.0.0.1', 'phpunit');

        $superPos = null;
        $rolePos = null;
        foreach ($connection->queries() as $index => $sql) {
            if ($superPos === null && str_contains($sql, 'FROM sand_system_user WHERE is_super')) {
                $superPos = $index;
            }
            if ($rolePos === null && str_contains($sql, 'FROM sand_system_role') && str_contains($sql, 'FOR UPDATE')) {
                $rolePos = $index;
            }
        }
        self::assertNotNull($superPos, '复制角色必须先锁活跃超管');
        self::assertNotNull($rolePos, '复制角色必须再锁源角色');
        self::assertLessThan($rolePos, $superPos);
    }

    private function login(int $userId): OrgActor
    {
        $authenticator = $this->createStub(Authenticator::class);
        $authenticator->method('authenticate')->willReturn(new AuthenticatedUser((string) $userId, 1));
        $actor = (new SessionPrincipalProvider($this->connection, $authenticator))->resolve(
            new Request("GET /api/admin/v1/users HTTP/1.1\r\nHost: example.test\r\nCookie: sandadmin_session=test-token\r\n\r\n"),
        );
        (new RequestContextStore())->clear();
        self::assertNotNull($actor);

        return $actor;
    }

    private function service(): RoleService
    {
        return new RoleService($this->connection, new OrgAudit($this->connection), new OrgIdempotency(null));
    }

    private function actor(): OrgActor
    {
        $this->connection->insert('sand_system_session', [
            'user_id' => 99,
            'sudo_until_time' => gmdate('Y-m-d H:i:s', time() + 600),
        ]);

        return new OrgActor(99, '测试账号', null, true, ['*'], (int) $this->connection->lastInsertId());
    }

    private function addRole(string $name): int
    {
        $this->connection->insert('sand_system_role', [
            'name' => $name,
            'data_scope' => 'self',
        ]);

        return (int) $this->connection->lastInsertId();
    }
}
