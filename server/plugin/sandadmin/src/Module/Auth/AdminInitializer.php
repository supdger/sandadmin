<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Infra\Auth\WeakPasswordList;
use Sandadmin\Infra\Auth\WeakPasswordRuntime;
use Sandadmin\Infra\Db\SqlDialect;

/** 首次管理员初始化：只负责创建闭环，重复执行绝不覆盖既有口令。 */
final class AdminInitializer
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return array{created:bool,username:string,user_id:int|null,existing_username:string|null}
     */
    public function initialize(string $username, #[\SensitiveParameter] string $password, string $phone, ?string $nickname = null): array
    {
        $username = trim($username);
        $phone = trim($phone);
        $resolvedNickname = $nickname === null || trim($nickname) === ''
            ? AdminInitText::text('user_nickname')
            : trim($nickname);
        $this->assertValid($username, $password, $phone, $resolvedNickname);

        return $this->connection->transactional(function () use ($username, $password, $phone, $resolvedNickname): array {
            $this->acquireInitLock();
            $roleId = $this->seedSystemDefaults();

            $existing = $this->connection->fetchAssociative(
                'SELECT id, username, phone FROM sand_system_user WHERE is_super AND status = 1 AND delete_time IS NULL ORDER BY id ASC LIMIT 1',
            );
            if (is_array($existing)) {
                $existingId = is_numeric($existing['id'] ?? null) ? (int) $existing['id'] : null;
                $name = is_string($existing['username'] ?? null) && $existing['username'] !== ''
                    ? $existing['username']
                    : (is_string($existing['phone'] ?? null) ? $existing['phone'] : '');
                $this->markInstallationComplete();

                return ['created' => false, 'username' => $username, 'user_id' => $existingId, 'existing_username' => $name];
            }
            $conflict = $this->connection->fetchOne(
                'SELECT COUNT(*) FROM sand_system_user WHERE delete_time IS NULL AND (lower(username) = lower(:username) OR phone = :phone)',
                ['username' => $username, 'phone' => $phone],
            );
            if (is_numeric($conflict) && (int) $conflict > 0) {
                throw new \RuntimeException(AdminInitText::text('account_or_phone_conflict'));
            }

            $userId = $this->insertUser($username, $password, $phone, $resolvedNickname, $this->ensureDept());
            $this->connection->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $roleId]);
            $this->markInstallationComplete();

            return ['created' => true, 'username' => $username, 'user_id' => $userId, 'existing_username' => null];
        });
    }

    /** 存量实例升级后的幂等权限对账：只补内置审计员新增只读码，不删历史授权。 */
    public function reconcileAuditorPermissions(): void
    {
        $this->connection->transactional(function (): void {
            $roleId = $this->connection->fetchOne(
                "SELECT id FROM sand_system_role WHERE code = 'audit_readonly' ORDER BY id ASC LIMIT 1",
            );
            if (!is_numeric($roleId)) {
                return;
            }
            $this->ensureRolePermissions((int) $roleId, [
                PermissionRegistry::LOGIN_LOG_INDEX,
                PermissionRegistry::AUDIT_LOG_INDEX,
            ]);
        });
    }

    public static function generatePassword(): string
    {
        $letters = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ';
        $digits = '23456789';
        $alphabet = $letters . $digits;
        $password = $letters[random_int(0, strlen($letters) - 1)]
            . $digits[random_int(0, strlen($digits) - 1)];
        while (strlen($password) < 20) {
            $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        $characters = str_split($password);
        for ($index = count($characters) - 1; $index > 0; $index--) {
            $swap = random_int(0, $index);
            [$characters[$index], $characters[$swap]] = [$characters[$swap], $characters[$index]];
        }

        return implode('', $characters);
    }

    /** 双库并发初始化原子互斥：确保单行安装记录存在后加 FOR UPDATE 行锁。 */
    private function acquireInitLock(): void
    {
        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof PostgreSQLPlatform) {
            $this->connection->executeStatement(
                'INSERT INTO sand_system_installation (id, host_version, setup_state)'
                . ' VALUES (1, \'1.0.0\', \'pending_password\') ON CONFLICT (id) DO NOTHING',
            );
            $this->connection->fetchOne('SELECT id FROM sand_system_installation WHERE id = 1 FOR UPDATE');

            return;
        }
        if ($platform instanceof AbstractMySQLPlatform) {
            $this->connection->executeStatement(
                'INSERT IGNORE INTO sand_system_installation (id, host_version, setup_state)'
                . ' VALUES (1, \'1.0.0\', \'pending_password\')',
            );
            $this->connection->fetchOne('SELECT id FROM sand_system_installation WHERE id = 1 FOR UPDATE');
        }
    }

    private function assertValid(string $username, #[\SensitiveParameter] string $password, string $phone, string $nickname): void
    {
        if (preg_match('/\A[A-Za-z0-9_]{4,20}\z/', $username) !== 1) {
            throw new \InvalidArgumentException(AdminInitText::text('username_format_invalid'));
        }
        if (preg_match('/\A1[0-9]{10}\z/', $phone) !== 1) {
            throw new \InvalidArgumentException(AdminInitText::text('phone_format_invalid'));
        }
        if (mb_strlen($nickname) < 1 || mb_strlen($nickname) > 20) {
            throw new \InvalidArgumentException(AdminInitText::text('nickname_format_invalid'));
        }
        if (preg_match('/\A[0-9]{11}\z/', $username) === 1 && $username !== $phone) {
            throw new \InvalidArgumentException(AdminInitText::text('numeric_username_must_equal_phone'));
        }
        if (mb_strlen($password, 'UTF-8') < 12 || preg_match('/[A-Za-z]/', $password) !== 1 || preg_match('/\d/', $password) !== 1) {
            throw new \InvalidArgumentException(AdminInitText::text('password_strength_invalid'));
        }
        if (strcasecmp($password, $username) === 0) {
            throw new \InvalidArgumentException(AdminInitText::text('password_same_as_username'));
        }
        if ($this->isWeakPassword($password)) {
            throw new \InvalidArgumentException(AdminInitText::text('weak_password_rejected'));
        }
    }

    private function isWeakPassword(string $password): bool
    {
        if (WeakPasswordRuntime::isWeak($password)) {
            return true;
        }
        if (WeakPasswordRuntime::ready()) {
            return false;
        }
        $path = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'resource' . DIRECTORY_SEPARATOR . 'security' . DIRECTORY_SEPARATOR . 'weak-passwords.txt';

        return WeakPasswordList::fromFile($path)->isWeak($password);
    }

    /**
     * 写入首次安装的中文基础数据。只补缺失行，不回写管理员后来改过的内容；
     * 返回超级管理员角色编号供首个用户绑定。
     */
    private function seedSystemDefaults(): int
    {
        $superRoleId = $this->ensureSuperRole();
        $this->ensureRole(
            AdminInitText::text('manager_role_name'),
            'admin',
            AdminInitText::text('manager_role_remark'),
            'all',
            $this->managerPermissions(),
        );
        $this->ensureRole(
            AdminInitText::text('auditor_role_name'),
            'audit_readonly',
            AdminInitText::text('auditor_role_remark'),
            'all',
            $this->auditorPermissions(),
            true,
        );
        $this->seedSettings();
        $this->seedDictTypes();

        return $superRoleId;
    }

    /** @return list<string> */
    private function managerPermissions(): array
    {
        return [
            PermissionRegistry::DEPT_INDEX,
            PermissionRegistry::DEPT_CREATE,
            PermissionRegistry::DEPT_UPDATE,
            PermissionRegistry::DEPT_DELETE,
            PermissionRegistry::POST_INDEX,
            PermissionRegistry::POST_CREATE,
            PermissionRegistry::POST_UPDATE,
            PermissionRegistry::POST_DELETE,
            PermissionRegistry::ROLE_INDEX,
            PermissionRegistry::DICT_INDEX,
            PermissionRegistry::DICT_CREATE,
            PermissionRegistry::DICT_UPDATE,
            PermissionRegistry::DICT_DELETE,
            PermissionRegistry::ANNOUNCEMENT_INDEX,
            PermissionRegistry::ANNOUNCEMENT_CREATE,
            PermissionRegistry::ANNOUNCEMENT_UPDATE,
            PermissionRegistry::ANNOUNCEMENT_DELETE,
            PermissionRegistry::ANNOUNCEMENT_PUBLISH,
            PermissionRegistry::ANNOUNCEMENT_REVOKE,
            PermissionRegistry::MENU_INDEX,
            PermissionRegistry::PLUGIN_INDEX,
            PermissionRegistry::UPDATE_INDEX,
            PermissionRegistry::TASK_INDEX,
            PermissionRegistry::FILE_INDEX,
            PermissionRegistry::FILE_DELETE,
        ];
    }

    /** @return list<string> */
    private function auditorPermissions(): array
    {
        return [
            PermissionRegistry::USER_INDEX,
            PermissionRegistry::DEPT_INDEX,
            PermissionRegistry::POST_INDEX,
            PermissionRegistry::ROLE_INDEX,
            PermissionRegistry::DICT_INDEX,
            PermissionRegistry::ANNOUNCEMENT_INDEX,
            PermissionRegistry::MENU_INDEX,
            PermissionRegistry::PLUGIN_INDEX,
            PermissionRegistry::UPDATE_INDEX,
            PermissionRegistry::TASK_INDEX,
            PermissionRegistry::FILE_INDEX,
            PermissionRegistry::LOGIN_LOG_INDEX,
            PermissionRegistry::AUDIT_LOG_INDEX,
        ];
    }

    /**
     * @param list<string> $permissions
     */
    private function ensureRole(string $name, string $code, string $remark, string $dataScope, array $permissions, bool $backfillMissing = false): void
    {
        $existing = $this->connection->fetchAssociative(
            'SELECT id, code FROM sand_system_role WHERE code = :code OR name = :name ORDER BY id ASC LIMIT 1',
            ['code' => $code, 'name' => $name],
        );
        if (is_array($existing)) {
            // 只有内置编码本身才视为存量内置角色；同名的用户自建角色保持原样。
            // 回填只补新增只读码，不删除实例上的历史授权，也不回写名称和说明。
            if ($backfillMissing && ($existing['code'] ?? null) === $code && is_numeric($existing['id'] ?? null)) {
                $this->ensureRolePermissions((int) $existing['id'], $permissions);
            }
            return;
        }

        $id = $this->insertAndReturnId(
            'INSERT INTO sand_system_role (name, code, remark, data_scope, is_system, is_super, status)'
            . ' VALUES (:name, :code, :remark, :data_scope, :is_system, :is_super, 1)',
            [
                'name' => $name,
                'code' => $code,
                'remark' => $remark,
                'data_scope' => $dataScope,
                'is_system' => $this->booleanValue(true),
                'is_super' => $this->booleanValue(false),
            ],
            'sand_system_role',
        );
        $this->ensureRolePermissions($id, $permissions);
    }

    /** @param list<string> $permissions */
    private function ensureRolePermissions(int $roleId, array $permissions): void
    {
        foreach (array_values(array_unique($permissions)) as $permission) {
            $exists = $this->connection->fetchOne(
                'SELECT COUNT(*) FROM sand_system_role_permission WHERE role_id = :role_id AND permission_code = :permission',
                ['role_id' => $roleId, 'permission' => $permission],
            );
            if (is_numeric($exists) && (int) $exists > 0) {
                continue;
            }
            $this->insertRolePermissionOnce($roleId, $permission);
        }
    }

    private function insertRolePermissionOnce(int $roleId, string $permission): void
    {
        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof PostgreSQLPlatform) {
            $this->connection->executeStatement(
                'INSERT INTO sand_system_role_permission (role_id, permission_code) VALUES (?, ?)'
                . ' ON CONFLICT (role_id, permission_code) DO NOTHING',
                [$roleId, $permission],
            );
            return;
        }
        if ($platform instanceof AbstractMySQLPlatform) {
            $this->connection->executeStatement(
                'INSERT IGNORE INTO sand_system_role_permission (role_id, permission_code) VALUES (?, ?)',
                [$roleId, $permission],
            );
            return;
        }

        $exists = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_role_permission WHERE role_id = ? AND permission_code = ?',
            [$roleId, $permission],
        );
        if (is_numeric($exists) && (int) $exists > 0) {
            return;
        }
        $this->connection->insert('sand_system_role_permission', [
            'role_id' => $roleId,
            'permission_code' => $permission,
        ]);
    }

    private function seedSettings(): void
    {
        $settings = [
            ['key' => 'site.name', 'value' => AdminInitText::text('site_name'), 'group' => 'basic'],
            ['key' => 'site.description', 'value' => AdminInitText::text('site_description'), 'group' => 'basic'],
            ['key' => 'site.locale', 'value' => 'zh_CN', 'group' => 'basic'],
            ['key' => 'site.timezone', 'value' => 'Asia/Shanghai', 'group' => 'basic'],
        ];
        foreach ($settings as $setting) {
            $this->ensureSetting($setting['key'], $setting['value'], $setting['group']);
        }
    }

    private function ensureSetting(string $key, mixed $value, string $group): void
    {
        $keyColumn = $this->quotedIdentifier('key');
        $exists = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_setting WHERE ' . $keyColumn . ' = :key',
            ['key' => $key],
        );
        if (is_numeric($exists) && (int) $exists > 0) {
            return;
        }
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            throw new \RuntimeException('system seed json encode failed');
        }

        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof PostgreSQLPlatform) {
            $this->connection->executeStatement(
                'INSERT INTO sand_system_setting ("key", "value", group_code) VALUES (:key, CAST(:value AS jsonb), :group_code)',
                ['key' => $key, 'value' => $encoded, 'group_code' => $group],
            );
            return;
        }
        if ($platform instanceof AbstractMySQLPlatform) {
            $this->connection->executeStatement(
                'INSERT INTO sand_system_setting (`key`, `value`, group_code) VALUES (:key, :value, :group_code)',
                ['key' => $key, 'value' => $encoded, 'group_code' => $group],
            );
            return;
        }
        $this->connection->executeStatement(
            'INSERT INTO sand_system_setting ("key", "value", group_code) VALUES (:key, :value, :group_code)',
            ['key' => $key, 'value' => $encoded, 'group_code' => $group],
        );
    }

    /**
     * @return list<array{code: string, name: string, remark: string, items: list<array{label: string, value: string, color: string|null, is_default: bool, sort: int}>}>
     */
    private function dictSeeds(): array
    {
        return [
            [
                'code' => 'system_status',
                'name' => AdminInitText::text('dict_status_name'),
                'remark' => AdminInitText::text('dict_status_remark'),
                'items' => [
                    ['label' => AdminInitText::text('dict_status_enabled'), 'value' => '1', 'color' => '#52C41A', 'is_default' => true, 'sort' => 1],
                    ['label' => AdminInitText::text('dict_status_disabled'), 'value' => '2', 'color' => '#8C8C8C', 'is_default' => false, 'sort' => 2],
                ],
            ],
            [
                'code' => 'system_gender',
                'name' => AdminInitText::text('dict_gender_name'),
                'remark' => AdminInitText::text('dict_gender_remark'),
                'items' => [
                    ['label' => AdminInitText::text('dict_gender_unknown'), 'value' => '0', 'color' => '#8C8C8C', 'is_default' => true, 'sort' => 1],
                    ['label' => AdminInitText::text('dict_gender_male'), 'value' => '1', 'color' => '#3491FA', 'is_default' => false, 'sort' => 2],
                    ['label' => AdminInitText::text('dict_gender_female'), 'value' => '2', 'color' => '#F77234', 'is_default' => false, 'sort' => 3],
                ],
            ],
            [
                'code' => 'system_boolean',
                'name' => AdminInitText::text('dict_boolean_name'),
                'remark' => AdminInitText::text('dict_boolean_remark'),
                'items' => [
                    ['label' => AdminInitText::text('dict_boolean_yes'), 'value' => '1', 'color' => '#52C41A', 'is_default' => true, 'sort' => 1],
                    ['label' => AdminInitText::text('dict_boolean_no'), 'value' => '0', 'color' => '#8C8C8C', 'is_default' => false, 'sort' => 2],
                ],
            ],
            [
                'code' => 'system_log_type',
                'name' => AdminInitText::text('dict_log_type_name'),
                'remark' => AdminInitText::text('dict_log_type_remark'),
                'items' => [
                    ['label' => AdminInitText::text('dict_log_type_login'), 'value' => 'login', 'color' => '#3491FA', 'is_default' => true, 'sort' => 1],
                    ['label' => AdminInitText::text('dict_log_type_operation'), 'value' => 'operation', 'color' => '#13C2C2', 'is_default' => false, 'sort' => 2],
                    ['label' => AdminInitText::text('dict_log_type_audit'), 'value' => 'audit', 'color' => '#7B61FF', 'is_default' => false, 'sort' => 3],
                    ['label' => AdminInitText::text('dict_log_type_security'), 'value' => 'security', 'color' => '#D83931', 'is_default' => false, 'sort' => 4],
                    ['label' => AdminInitText::text('dict_log_type_system'), 'value' => 'system', 'color' => '#8C8C8C', 'is_default' => false, 'sort' => 5],
                ],
            ],
        ];
    }

    private function seedDictTypes(): void
    {
        foreach ($this->dictSeeds() as $type) {
            $typeId = $this->connection->fetchOne(
                'SELECT id FROM sand_system_dict_type'
                . ' WHERE code = :code AND is_system AND extension_key IS NULL ORDER BY id ASC LIMIT 1',
                ['code' => $type['code']],
            );
            if (!is_numeric($typeId)) {
                $occupied = $this->connection->fetchOne(
                    'SELECT id FROM sand_system_dict_type WHERE code = :code OR name = :name ORDER BY id ASC LIMIT 1',
                    ['code' => $type['code'], 'name' => $type['name']],
                );
                if (is_numeric($occupied)) {
                    continue;
                }
                $typeId = $this->insertAndReturnId(
                    'INSERT INTO sand_system_dict_type (code, name, remark, is_system)'
                    . ' VALUES (:code, :name, :remark, :is_system)',
                    [
                        'code' => $type['code'],
                        'name' => $type['name'],
                        'remark' => $type['remark'],
                        'is_system' => $this->booleanValue(true),
                    ],
                    'sand_system_dict_type',
                );
            }
            $typeId = (int) $typeId;
            foreach ($type['items'] as $item) {
                $this->ensureDictItem($typeId, $item);
            }
        }
    }

    /** @param array{label: string, value: string, color: string|null, is_default: bool, sort: int} $item */
    private function ensureDictItem(int $typeId, array $item): void
    {
        $exists = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_dict_item WHERE type_id = :type_id AND (label = :label OR value = :value)',
            ['type_id' => $typeId, 'label' => $item['label'], 'value' => $item['value']],
        );
        if (is_numeric($exists) && (int) $exists > 0) {
            return;
        }
        $isDefault = $item['is_default'];
        if ($isDefault) {
            $defaultExists = $this->connection->fetchOne(
                'SELECT COUNT(*) FROM sand_system_dict_item WHERE type_id = :type_id AND is_default',
                ['type_id' => $typeId],
            );
            if (is_numeric($defaultExists) && (int) $defaultExists > 0) {
                $isDefault = false;
            }
        }
        $this->connection->executeStatement(
            'INSERT INTO sand_system_dict_item (type_id, label, value, color, is_default, is_system, status, sort)'
            . ' VALUES (:type_id, :label, :value, :color, :is_default, :is_system, 1, :sort)',
            [
                'type_id' => $typeId,
                'label' => $item['label'],
                'value' => $item['value'],
                'color' => $item['color'],
                'is_default' => $this->booleanValue($isDefault),
                'is_system' => $this->booleanValue(true),
                'sort' => $item['sort'],
            ],
        );
    }

    private function quotedIdentifier(string $identifier): string
    {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $identifier) !== 1) {
            throw new \InvalidArgumentException('invalid sql identifier');
        }
        if ($this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            return '`' . $identifier . '`';
        }

        return '"' . $identifier . '"';
    }

    private function ensureDept(): int
    {
        $id = $this->connection->fetchOne(
            'SELECT id FROM sand_system_dept WHERE parent_id IS NULL AND name = :name ORDER BY id ASC LIMIT 1',
            ['name' => AdminInitText::text('dept_name')],
        );
        if (is_numeric($id)) {
            return (int) $id;
        }

        return $this->insertAndReturnId(
            'INSERT INTO sand_system_dept (parent_id, name, sort, status) VALUES (NULL, :name, 0, 1)',
            ['name' => AdminInitText::text('dept_name')],
            'sand_system_dept',
        );
    }

    private function ensureSuperRole(): int
    {
        $id = $this->connection->fetchOne('SELECT id FROM sand_system_role WHERE is_super ORDER BY id ASC LIMIT 1');
        if (is_numeric($id)) {
            return (int) $id;
        }

        return $this->insertAndReturnId(
            'INSERT INTO sand_system_role (name, code, remark, data_scope, is_system, is_super, status)'
            . ' VALUES (:name, :code, :remark, \'all\', :is_system, :is_super, 1)',
            [
                'name' => AdminInitText::text('role_name'),
                'code' => 'super',
                'remark' => AdminInitText::text('role_remark'),
                'is_system' => $this->booleanValue(true),
                'is_super' => $this->booleanValue(true),
            ],
            'sand_system_role',
        );
    }

    private function insertUser(string $username, #[\SensitiveParameter] string $password, string $phone, string $nickname, int $deptId): int
    {
        return $this->insertAndReturnId(
            'INSERT INTO sand_system_user (username, phone, nickname, dept_id, password_hash, password_policy_tier,'
            . ' must_change_password, must_change_reason, is_super, is_admin, status)'
            . ' VALUES (:username, :phone, :nickname, :dept_id, :password_hash, \'admin\','
            . ' :must_change, NULL, :is_super, :is_admin, 1)',
            [
                'username' => $username,
                'phone' => $phone,
                'nickname' => $nickname,
                'dept_id' => $deptId,
                'password_hash' => password_hash($password, PASSWORD_ARGON2ID),
                'must_change' => $this->booleanValue(false),
                'is_super' => $this->booleanValue(true),
                'is_admin' => $this->booleanValue(true),
            ],
            'sand_system_user',
        );
    }

    private function markInstallationComplete(): void
    {
        $exists = $this->connection->fetchOne('SELECT COUNT(*) FROM sand_system_installation WHERE id = 1');
        if (is_numeric($exists) && (int) $exists > 0) {
            $this->connection->executeStatement(
                'UPDATE sand_system_installation SET setup_state = \'completed\', setup_complete_time = COALESCE(setup_complete_time, CURRENT_TIMESTAMP),'
                . ' update_time = CURRENT_TIMESTAMP WHERE id = 1',
            );

            return;
        }
        $this->connection->executeStatement(
            'INSERT INTO sand_system_installation (id, host_version, setup_state, setup_complete_time)'
            . ' VALUES (1, \'1.0.0\', \'completed\', CURRENT_TIMESTAMP)',
        );
    }

    private function booleanValue(bool $value): int
    {
        // PostgreSQL/MySQL 的 boolean 输入都接受 0/1；PDO 对 false 直绑会转成空串。
        return $value ? 1 : 0;
    }

    /** @param array<string, mixed> $params */
    private function insertAndReturnId(string $sql, array $params, string $table): int
    {
        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof PostgreSQLPlatform || $platform instanceof AbstractMySQLPlatform) {
            $inserted = SqlDialect::fromConnection($this->connection)->insertAndReturn(
                $this->connection,
                $sql,
                $params,
                $table,
                ['id'],
            );

            return is_numeric($inserted['id'] ?? null) ? (int) $inserted['id'] : 0;
        }
        $this->connection->executeStatement($sql, $params);
        $id = $this->connection->lastInsertId();

        return is_numeric($id) ? (int) $id : 0;
    }
}
