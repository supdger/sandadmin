#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Db\SqlDialect;

/**
 * 中文企业演示数据初始化器。
 * 只写正式迁移已声明的 sand_system_* 表；可重复执行，--reset 只在显式 local/dev 标识下可用。
 */
final class DemoSeed
{
    private const MARKER_KEY = 'dev.seed_demo_completed';

    private readonly SqlDialect $dialect;

    /** @var array<string, int> */
    private array $deptIds = [];

    /** @var array<string, int> */
    private array $roleIds = [];

    /** @var array<string, int> */
    private array $userIds = [];

    private int $postId = 0;

    public function __construct(private readonly Connection $connection)
    {
        $this->dialect = SqlDialect::fromConnection($connection);
    }

    /** @return array{users: int, roles: int, depts: int, dicts: int, announcements: int, tasks: int} */
    public function seed(): array
    {
        return $this->connection->transactional(function (): array {
            $this->seedDepts();
            $this->seedPosts();
            $this->seedRoles();
            $this->seedUsers();
            $this->seedDicts();
            $this->seedSettings();
            $this->seedAnnouncements();
            $this->seedTasks();
            $this->seedInstallation();
            $this->markSeeded();

            return [
                'users' => count($this->userIds),
                'roles' => count($this->roleIds),
                'depts' => count($this->deptIds),
                'dicts' => 2,
                'announcements' => 2,
                'tasks' => 1,
            ];
        });
    }

    public function alreadySeeded(): bool
    {
        $keySql = $this->dialect->identifier('key');

        return $this->fetchOne(
            'SELECT COUNT(*) FROM sand_system_setting WHERE ' . $keySql . ' = :key',
            ['key' => self::MARKER_KEY],
        ) > 0;
    }

    public function reset(): void
    {
        $tables = $this->systemTables();
        if ($tables === []) {
            return;
        }
        if ($this->dialect->isPostgresql()) {
            $quoted = array_map(fn (string $table): string => $this->dialect->identifier($table), $tables);
            $this->connection->executeStatement('TRUNCATE TABLE ' . implode(', ', $quoted) . ' RESTART IDENTITY');
            return;
        }

        $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($tables as $table) {
                $this->connection->executeStatement('TRUNCATE TABLE ' . $this->dialect->identifier($table));
            }
        } finally {
            $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    private function markSeeded(): void
    {
        $keySql = $this->dialect->identifier('key');
        $this->connection->executeStatement(
            'INSERT INTO sand_system_setting (' . $keySql . ', value, group_code) VALUES (:key, '
            . $this->dialect->jsonParameter(':value') . ', :group_code)',
            ['key' => self::MARKER_KEY, 'value' => json_encode(['completed' => true], JSON_THROW_ON_ERROR), 'group_code' => 'dev'],
        );
    }

    private function seedDepts(): void
    {
        $root = $this->ensureDept(null, '沙盒示例集团', 0);
        $manage = $this->ensureDept($root, '综合管理部', 10);
        $research = $this->ensureDept($root, '产品研发部', 20);
        $operation = $this->ensureDept($root, '运营中心', 30);
        $this->ensureDept($research, '平台研发组', 10);
        $this->ensureDept($operation, '客户成功组', 10);
        $this->deptIds = [
            'root' => $root,
            'manage' => $manage,
            'research' => $research,
            'operation' => $operation,
        ];
    }

    private function seedPosts(): void
    {
        $this->ensurePost('运维工程师', '负责系统巡检、发布与故障处理', 10);
        $this->postId = $this->ensurePost('审计专员', '负责只读查看与合规审计', 20);
        $this->ensurePost('产品经理', '负责需求与公告内容协同', 30);
    }

    private function seedRoles(): void
    {
        $super = $this->ensureRole('超级管理员', 'super', '拥有全部系统权限', 'all', true, true);
        $ops = $this->ensureRole('运维管理员', 'ops_admin', '负责系统运维与日常内容维护', 'all', true, false);
        $audit = $this->ensureRole('只读审计员', 'readonly_auditor', '只能查看，不能新增、修改或删除', 'all', true, false);
        $this->roleIds = ['super' => $super, 'ops' => $ops, 'audit' => $audit];

        $this->replaceRolePermissions($super, PermissionRegistry::CODES);
        $this->replaceRolePermissions($ops, $this->operationsPermissions());
        $this->replaceRolePermissions($audit, $this->readOnlyPermissions());
    }

    private function seedUsers(): void
    {
        $admin = $this->ensureUser([
            'username' => 'admin',
            'phone' => '13900001001',
            'nickname' => '系统管理员',
            'email' => 'admin@example.com',
            'dept_id' => $this->deptIds['manage'],
            'post_id' => null,
            'password' => 'SandDemo#2026',
            'tier' => 'admin',
            'is_super' => true,
            'is_admin' => true,
        ], 0);
        $this->connection->executeStatement(
            'UPDATE sand_system_user SET created_by = :id, updated_by = :id WHERE id = :id',
            ['id' => $admin],
        );

        $ops = $this->ensureUser([
            'username' => 'opsadmin',
            'phone' => '13900001002',
            'nickname' => '运维值班员',
            'email' => 'ops@example.com',
            'dept_id' => $this->deptIds['operation'],
            'post_id' => null,
            'password' => 'OpsDemo#2026',
            'tier' => 'normal',
            'is_super' => false,
            'is_admin' => true,
        ], $admin);
        $auditor = $this->ensureUser([
            'username' => 'auditor',
            'phone' => '13900001003',
            'nickname' => '审计观察员',
            'email' => 'audit@example.com',
            'dept_id' => $this->deptIds['manage'],
            'post_id' => $this->postId,
            'password' => 'AuditDemo#2026',
            'tier' => 'normal',
            'is_super' => false,
            'is_admin' => false,
        ], $admin);
        $this->userIds = ['admin' => $admin, 'ops' => $ops, 'auditor' => $auditor];

        $this->replaceUserRoles($admin, [$this->roleIds['super']]);
        $this->replaceUserRoles($ops, [$this->roleIds['ops']]);
        $this->replaceUserRoles($auditor, [$this->roleIds['audit']]);

        $this->connection->executeStatement(
            'UPDATE sand_system_dept SET leader_id = :leader WHERE id = :dept',
            ['leader' => $admin, 'dept' => $this->deptIds['manage']],
        );
        $this->connection->executeStatement(
            'UPDATE sand_system_dept SET leader_id = :leader WHERE id = :dept',
            ['leader' => $ops, 'dept' => $this->deptIds['operation']],
        );
    }

    private function seedDicts(): void
    {
        $customerType = $this->ensureDictType('demo_customer_level', '客户等级', '演示企业客户分级', true);
        $this->ensureDictItem($customerType, '战略客户', 'strategic', 'red', true, 10);
        $this->ensureDictItem($customerType, '重点客户', 'key', 'orange', false, 20);
        $this->ensureDictItem($customerType, '普通客户', 'normal', 'blue', false, 30);

        $priorityType = $this->ensureDictType('demo_ticket_priority', '工单优先级', '演示工单处理顺序', true);
        $this->ensureDictItem($priorityType, '紧急', 'urgent', 'red', false, 10);
        $this->ensureDictItem($priorityType, '高', 'high', 'orange', false, 20);
        $this->ensureDictItem($priorityType, '普通', 'normal', 'blue', true, 30);
    }

    private function seedSettings(): void
    {
        $this->putSetting('basic.site_name', ['text' => '沙盒演示企业'], 'basic');
        $this->putSetting('basic.locale', ['text' => 'zh-CN'], 'basic');
        $this->putSetting('login.captcha_after_failures', ['number' => 3], 'login');
        $this->putSetting('users.default_password_hint', ['text' => '首次登录后请立即修改演示密码'], 'users');
    }

    private function seedAnnouncements(): void
    {
        $admin = $this->userIds['admin'];
        $this->ensureAnnouncement([
            'title' => '岁末安全生产巡检通知',
            'content' => '<p>请各部门在本周五前完成办公区域、机房与账号权限自查，发现异常请及时上报综合管理部。</p>',
            'scope' => 'all',
            'level' => 'important',
            'pinned' => true,
            'state' => 'published',
            'created_by' => $admin,
        ], []);
        $this->ensureAnnouncement([
            'title' => '客户系统例行维护公告',
            'content' => '<p>本周六 22:00 至 23:00 进行数据库例行维护，期间可能出现短暂只读。请运维值班员提前通知客户成功组。</p>',
            'scope' => 'dept',
            'level' => 'normal',
            'pinned' => false,
            'state' => 'published',
            'created_by' => $admin,
        ], [$this->deptIds['operation'], $this->deptIds['research']]);
    }

    private function seedTasks(): void
    {
        $admin = $this->userIds['admin'];
        $key = 'demo-seed-report';
        $found = $this->fetchOne(
            'SELECT id FROM sand_system_task_run WHERE type = :type AND idempotency_key = :key',
            ['type' => 'demo.report', 'key' => $key],
        );
        $payload = json_encode(['report' => 'seed-demo', 'source' => 'tools/dev-stack'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $result = json_encode(['summary' => '演示经营日报已生成', 'rows' => 3], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $params = [
            'payload' => $payload,
            'result' => $result,
            'created_by' => $admin,
            'key' => $key,
        ];
        if ($found > 0) {
            $this->connection->executeStatement(
                'UPDATE sand_system_task_run SET payload = ' . $this->dialect->jsonParameter(':payload')
                . ', state = \'succeeded\', stage = \'已完成\', progress = 100, result = ' . $this->dialect->jsonParameter(':result')
                . ', attempt = 1, start_time = CURRENT_TIMESTAMP, finish_time = CURRENT_TIMESTAMP, update_time = CURRENT_TIMESTAMP'
                . ' WHERE type = :type AND idempotency_key = :key',
                $params + ['type' => 'demo.report'],
            );
            return;
        }

        $params['public_id'] = Uuid::uuid4()->toString();
        $this->connection->executeStatement(
            'INSERT INTO sand_system_task_run (public_id, type, payload, state, stage, progress, result, created_by, idempotency_key, attempt, start_time, finish_time)'
            . ' VALUES (' . $this->dialect->uuidParameter(':public_id') . ', :type, ' . $this->dialect->jsonParameter(':payload')
            . ', \'succeeded\', \'已完成\', 100, ' . $this->dialect->jsonParameter(':result')
            . ', :created_by, :key, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
            $params + ['type' => 'demo.report'],
        );
    }

    private function seedInstallation(): void
    {
        $exists = $this->fetchOne('SELECT id FROM sand_system_installation WHERE id = 1', []);
        if ($exists > 0) {
            $this->connection->executeStatement(
                'UPDATE sand_system_installation SET host_version = :version, setup_state = \'completed\','
                . ' setup_complete_time = COALESCE(setup_complete_time, CURRENT_TIMESTAMP), update_time = CURRENT_TIMESTAMP WHERE id = 1',
                ['version' => '1.0.0'],
            );
            return;
        }
        $this->insertRow('sand_system_installation', [
            'id' => 1,
            'host_version' => '1.0.0',
            'setup_state' => 'completed',
            'setup_complete_time' => $this->now(),
        ]);
    }

    private function ensureDept(?int $parentId, string $name, int $sort): int
    {
        $sql = 'SELECT id FROM sand_system_dept WHERE name = :name AND parent_id ' . ($parentId === null ? 'IS NULL' : '= :parent');
        $params = ['name' => $name];
        if ($parentId !== null) {
            $params['parent'] = $parentId;
        }
        $id = $this->fetchOne($sql, $params);
        if ($id > 0) {
            $this->connection->executeStatement(
                'UPDATE sand_system_dept SET sort = :sort, status = 1, update_time = CURRENT_TIMESTAMP WHERE id = :id',
                ['sort' => $sort, 'id' => $id],
            );
            return $id;
        }
        $this->insertRow('sand_system_dept', [
            'parent_id' => $parentId,
            'name' => $name,
            'sort' => $sort,
            'status' => 1,
        ]);

        return $this->fetchOne($sql, $params);
    }

    private function ensurePost(string $name, string $remark, int $sort): int
    {
        $id = $this->fetchOne('SELECT id FROM sand_system_post WHERE name = :name', ['name' => $name]);
        if ($id > 0) {
            $this->connection->executeStatement(
                'UPDATE sand_system_post SET remark = :remark, sort = :sort, status = 1, update_time = CURRENT_TIMESTAMP WHERE id = :id',
                ['remark' => $remark, 'sort' => $sort, 'id' => $id],
            );
            return $id;
        }
        $this->insertRow('sand_system_post', [
            'name' => $name,
            'remark' => $remark,
            'sort' => $sort,
            'status' => 1,
        ]);

        return $this->fetchOne('SELECT id FROM sand_system_post WHERE name = :name', ['name' => $name]);
    }

    private function ensureRole(string $name, string $code, string $remark, string $scope, bool $system, bool $super): int
    {
        $id = $this->fetchOne('SELECT id FROM sand_system_role WHERE code = :code OR name = :name', ['code' => $code, 'name' => $name]);
        $row = [
            'name' => $name,
            'code' => $code,
            'remark' => $remark,
            'data_scope' => $scope,
            'is_system' => $system,
            'is_super' => $super,
            'status' => 1,
        ];
        if ($id > 0) {
            $this->updateRow('sand_system_role', $row, 'id = :seed_id', ['seed_id' => $id]);
            return $id;
        }
        $this->insertRow('sand_system_role', $row);

        return $this->fetchOne('SELECT id FROM sand_system_role WHERE code = :code', ['code' => $code]);
    }

    /** @param array{username: string, phone: string, nickname: string, email: string, dept_id: int, post_id: ?int, password: string, tier: string, is_super: bool, is_admin: bool} $draft */
    private function ensureUser(array $draft, int $createdBy): int
    {
        $id = $this->fetchOne(
            'SELECT id FROM sand_system_user WHERE (lower(username) = lower(:username) OR phone = :phone) AND delete_time IS NULL',
            ['username' => $draft['username'], 'phone' => $draft['phone']],
        );
        $row = [
            'username' => $draft['username'],
            'phone' => $draft['phone'],
            'nickname' => $draft['nickname'],
            'email' => $draft['email'],
            'dept_id' => $draft['dept_id'],
            'post_id' => $draft['post_id'],
            'password_hash' => password_hash($draft['password'], PASSWORD_ARGON2ID),
            'password_changed_time' => $this->now(),
            'password_policy_tier' => $draft['tier'],
            'must_change_password' => false,
            'must_change_reason' => null,
            'is_super' => $draft['is_super'],
            'is_admin' => $draft['is_admin'],
            'status' => 1,
            'updated_by' => $createdBy > 0 ? $createdBy : null,
        ];
        if ($id > 0) {
            $this->updateRow('sand_system_user', $row, 'id = :seed_id', ['seed_id' => $id]);
            return $id;
        }
        $row['created_by'] = $createdBy > 0 ? $createdBy : null;
        $this->insertRow('sand_system_user', $row);

        return $this->fetchOne(
            'SELECT id FROM sand_system_user WHERE lower(username) = lower(:username) AND delete_time IS NULL',
            ['username' => $draft['username']],
        );
    }

    /** @param list<int> $roleIds */
    private function replaceUserRoles(int $userId, array $roleIds): void
    {
        $this->connection->executeStatement('DELETE FROM sand_system_user_role WHERE user_id = :id', ['id' => $userId]);
        foreach (array_unique($roleIds) as $roleId) {
            $this->insertRow('sand_system_user_role', ['user_id' => $userId, 'role_id' => $roleId]);
        }
    }

    /** @param list<string> $codes */
    private function replaceRolePermissions(int $roleId, array $codes): void
    {
        $this->connection->executeStatement('DELETE FROM sand_system_role_permission WHERE role_id = :id', ['id' => $roleId]);
        foreach (array_unique($codes) as $code) {
            $this->insertRow('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => $code]);
        }
    }

    private function ensureDictType(string $code, string $name, string $remark, bool $system): int
    {
        $id = $this->fetchOne('SELECT id FROM sand_system_dict_type WHERE code = :code OR name = :name', ['code' => $code, 'name' => $name]);
        $row = [
            'code' => $code,
            'name' => $name,
            'remark' => $remark,
            'is_system' => $system,
        ];
        if ($id > 0) {
            $this->updateRow('sand_system_dict_type', $row, 'id = :seed_id', ['seed_id' => $id]);
            return $id;
        }
        $this->insertRow('sand_system_dict_type', $row);

        return $this->fetchOne('SELECT id FROM sand_system_dict_type WHERE code = :code', ['code' => $code]);
    }

    private function ensureDictItem(int $typeId, string $label, string $value, string $color, bool $default, int $sort): int
    {
        $id = $this->fetchOne(
            'SELECT id FROM sand_system_dict_item WHERE type_id = :type AND (label = :label OR value = :value)',
            ['type' => $typeId, 'label' => $label, 'value' => $value],
        );
        $row = [
            'type_id' => $typeId,
            'label' => $label,
            'value' => $value,
            'color' => $color,
            'is_default' => $default,
            'is_system' => true,
            'status' => 1,
            'sort' => $sort,
        ];
        if ($id > 0) {
            $this->updateRow('sand_system_dict_item', $row, 'id = :seed_id', ['seed_id' => $id]);
            return $id;
        }
        $this->insertRow('sand_system_dict_item', $row);

        return $this->fetchOne(
            'SELECT id FROM sand_system_dict_item WHERE type_id = :type AND value = :value',
            ['type' => $typeId, 'value' => $value],
        );
    }

    /** @param array{title: string, content: string, scope: string, level: string, pinned: bool, state: string, created_by: int} $draft @param list<int> $deptIds */
    private function ensureAnnouncement(array $draft, array $deptIds): int
    {
        $id = $this->fetchOne('SELECT id FROM sand_system_announcement WHERE title = :title ORDER BY id LIMIT 1', ['title' => $draft['title']]);
        $row = [
            'title' => $draft['title'],
            'content' => $draft['content'],
            'scope' => $draft['scope'],
            'level' => $draft['level'],
            'pinned' => $draft['pinned'],
            'state' => $draft['state'],
            'published_time' => $this->now(),
            'expire_time' => null,
            'updated_by' => $draft['created_by'],
        ];
        if ($id > 0) {
            $this->updateRow('sand_system_announcement', $row, 'id = :seed_id', ['seed_id' => $id]);
        } else {
            $row['created_by'] = $draft['created_by'];
            $this->insertRow('sand_system_announcement', $row);
            $id = $this->fetchOne('SELECT id FROM sand_system_announcement WHERE title = :title ORDER BY id DESC LIMIT 1', ['title' => $draft['title']]);
        }

        $this->connection->executeStatement('DELETE FROM sand_system_announcement_dept WHERE announcement_id = :id', ['id' => $id]);
        foreach (array_unique($deptIds) as $deptId) {
            $this->insertRow('sand_system_announcement_dept', ['announcement_id' => $id, 'dept_id' => $deptId]);
        }

        return $id;
    }

    /** @param array<string, mixed> $value */
    private function putSetting(string $key, array $value, string $group): void
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $keySql = $this->dialect->identifier('key');
        $exists = $this->fetchOne(
            'SELECT COUNT(*) FROM sand_system_setting WHERE ' . $keySql . ' = :key',
            ['key' => $key],
        );
        if ($exists > 0) {
            $this->connection->executeStatement(
                'UPDATE sand_system_setting SET value = ' . $this->dialect->jsonParameter(':value')
                . ', group_code = :group_code, update_time = CURRENT_TIMESTAMP WHERE ' . $keySql . ' = :key',
                ['value' => $json, 'group_code' => $group, 'key' => $key],
            );
            return;
        }
        $this->connection->executeStatement(
            'INSERT INTO sand_system_setting (' . $keySql . ', value, group_code) VALUES (:key, '
            . $this->dialect->jsonParameter(':value') . ', :group_code)',
            ['key' => $key, 'value' => $json, 'group_code' => $group],
        );
    }

    /** @return list<string> */
    private function operationsPermissions(): array
    {
        $writablePrefixes = [
            'system:announcement:',
            'system:dict:',
            'system:file:',
            'system:menu:',
            'system:plugin:',
            'system:post:',
            'system:task:',
            'system:update:',
        ];
        $codes = [];
        foreach (PermissionRegistry::CODES as $code) {
            if (str_ends_with($code, ':index')) {
                $codes[] = $code;
                continue;
            }
            foreach ($writablePrefixes as $prefix) {
                if (str_starts_with($code, $prefix)) {
                    $codes[] = $code;
                    break;
                }
            }
        }

        return array_values(array_unique($codes));
    }

    /** @return list<string> */
    private function readOnlyPermissions(): array
    {
        return array_values(array_filter(
            PermissionRegistry::CODES,
            static fn (string $code): bool => str_ends_with($code, ':index'),
        ));
    }

    /** @return list<string> */
    private function systemTables(): array
    {
        if ($this->dialect->isPostgresql()) {
            $rows = $this->connection->fetchFirstColumn(
                "SELECT tablename FROM pg_tables WHERE schemaname = 'public'"
                . " AND tablename LIKE 'sand_system_%' AND tablename <> 'sand_system_schema_migration' ORDER BY tablename",
            );
        } else {
            $rows = $this->connection->fetchFirstColumn(
                "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()"
                . " AND table_name LIKE 'sand_system_%' AND table_name <> 'sand_system_schema_migration' ORDER BY table_name",
            );
        }
        $tables = [];
        foreach ($rows as $row) {
            if (is_string($row) && preg_match('/^sand_system_[a-z0-9_]+$/', $row) === 1) {
                $tables[] = $row;
            }
        }

        return $tables;
    }

    /** @param array<string, mixed> $params */
    private function fetchOne(string $sql, array $params): int
    {
        $value = $this->connection->fetchOne($sql, $params);
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        return 0;
    }

    /** @param array<string, mixed> $row */
    private function insertRow(string $table, array $row): void
    {
        $columns = [];
        $placeholders = [];
        $params = [];
        $types = [];
        $index = 0;
        foreach ($row as $column => $value) {
            $this->assertName((string) $column);
            $columns[] = $this->dialect->identifier((string) $column);
            $placeholders[] = ':v' . $index;
            $params['v' . $index] = $value;
            $types['v' . $index] = $value === null ? ParameterType::NULL : (is_bool($value) ? ParameterType::BOOLEAN : (is_int($value) ? ParameterType::INTEGER : ParameterType::STRING));
            $index++;
        }
        $this->connection->executeStatement(
            'INSERT INTO ' . $this->dialect->identifier($table) . ' (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')',
            $params,
            $types,
        );
    }

    /** @param array<string, mixed> $row @param array<string, mixed> $extraParams */
    private function updateRow(string $table, array $row, string $whereSql, array $extraParams): void
    {
        $sets = [];
        $params = [];
        $types = [];
        $index = 0;
        foreach ($row as $column => $value) {
            $this->assertName((string) $column);
            $sets[] = $this->dialect->identifier((string) $column) . ' = :v' . $index;
            $params['v' . $index] = $value;
            $types['v' . $index] = $value === null ? ParameterType::NULL : (is_bool($value) ? ParameterType::BOOLEAN : (is_int($value) ? ParameterType::INTEGER : ParameterType::STRING));
            $index++;
        }
        $this->connection->executeStatement(
            'UPDATE ' . $this->dialect->identifier($table) . ' SET ' . implode(', ', $sets) . ', update_time = CURRENT_TIMESTAMP WHERE ' . $whereSql,
            $params + $extraParams,
            $types,
        );
    }

    private function assertName(string $name): void
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1) {
            throw new InvalidArgumentException('字段名不符合蛇形白名单');
        }
    }

    private function now(): string
    {
        return $this->dialect->formatTime(new DateTimeImmutable('now', new DateTimeZone('UTC')));
    }
}

/** @return array<string, string|bool> */
function seedOptions(array $argv): array
{
    $options = ['reset' => false, 'env' => '', 'dsn' => ''];
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--reset') {
            $options['reset'] = true;
            continue;
        }
        if (preg_match('/^--(env|dsn)=(.*)$/', $arg, $match) === 1) {
            $options[$match[1]] = $match[2];
            continue;
        }
        if ($arg === '--help' || $arg === '-h') {
            $options['help'] = true;
            continue;
        }
        fwrite(STDERR, "未知参数：{$arg}\n");
        exit(2);
    }

    return $options;
}

function seedUsage(): void
{
    fwrite(STDERR, <<<'TXT'
用法：php tools/dev-stack/seed-demo.php [--dsn=pgsql://user:pass@host:5432/db] [--reset --env=local]
  默认从 DB_TYPE、DB_HOST、DB_PORT、DB_NAME、DB_USER、DB_PASSWORD 读连接。
  --reset 会清空全部 sand_system_* 业务表（保留迁移账本），必须同时显式传 --env=local 或 --env=dev。
TXT);
}

function seedDsn(): ?string
{
    foreach (['SAND_TEST_DB_URL', 'DB_URL'] as $name) {
        $value = getenv($name);
        if (is_string($value) && $value !== '') {
            return $value;
        }
    }
    $host = getenv('DB_HOST');
    $port = getenv('DB_PORT');
    $database = getenv('DB_NAME');
    $user = getenv('DB_USER');
    if (!is_string($host) || $host === '' || !is_string($port) || $port === '' || !is_string($database) || $database === '' || !is_string($user) || $user === '') {
        return null;
    }
    $password = getenv('DB_PASSWORD');
    $password = is_string($password) ? $password : '';
    $type = getenv('DB_TYPE');
    $driver = is_string($type) && $type !== '' ? DatabaseUrlParser::normalizeDriver($type) : 'pdo_pgsql';
    $scheme = $driver === 'pdo_mysql' ? 'mysql' : 'pgsql';

    return sprintf('%s://%s:%s@%s:%d/%s', $scheme, $user, rawurlencode($password), $host, (int) $port, $database);
}

$options = seedOptions($argv);
if (($options['help'] ?? false) === true) {
    seedUsage();
    exit(0);
}

$repoRoot = dirname(__DIR__, 2);
$autoload = $repoRoot . '/server/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "缺少后端依赖：请先执行 cd server && composer install\n");
    exit(2);
}
require $autoload;

$dsn = is_string($options['dsn']) && $options['dsn'] !== '' ? $options['dsn'] : seedDsn();
if ($dsn === null) {
    fwrite(STDERR, "缺少数据库连接：请传 --dsn 或设置 DB_* 环境变量\n");
    exit(2);
}

if (($options['reset'] ?? false) === true) {
    $seedEnv = is_string($options['env']) ? strtolower($options['env']) : '';
    if (!in_array($seedEnv, ['local', 'dev'], true)) {
        fwrite(STDERR, "拒绝清库：--reset 必须显式搭配 --env=local 或 --env=dev\n");
        exit(2);
    }
    $appEnv = getenv('APP_ENV');
    if (is_string($appEnv) && in_array(strtolower($appEnv), ['production', 'prod'], true)) {
        fwrite(STDERR, "拒绝清库：当前 APP_ENV 是生产环境\n");
        exit(2);
    }
}

try {
    $connection = DriverManager::getConnection(DatabaseUrlParser::parse($dsn));
    $seed = new DemoSeed($connection);
    if (($options['reset'] ?? false) === true) {
        $seed->reset();
        echo "PASS 演示库已按 {$options['env']} 标识清空（迁移账本保留）\n";
    }
    if (($options['reset'] ?? false) !== true && $seed->alreadySeeded()) {
        echo "PASS 演示数据已初始化，本次跳过；如需重建请显式使用 --reset --env=local\n";
        exit(0);
    }
    $summary = $seed->seed();
    echo 'PASS 中文演示数据已就绪：'
        . '部门 ' . $summary['depts']
        . '，角色 ' . $summary['roles']
        . '，用户 ' . $summary['users']
        . '，选项组 ' . $summary['dicts']
        . '，公告 ' . $summary['announcements']
        . '，任务 ' . $summary['tasks'] . PHP_EOL;
    echo "演示账号：admin / SandDemo#2026；opsadmin / OpsDemo#2026；auditor / AuditDemo#2026\n";
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, '演示数据初始化失败：' . $error::class . ' ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
