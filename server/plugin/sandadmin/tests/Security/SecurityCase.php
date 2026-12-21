<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Security;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Http\BizKernel;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Module\Auth\LoginService;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgSql;

/** 安全回归用例共用的真库基座；每个用例在独立空库状态上构造最小夹具。 */
abstract class SecurityCase extends TestCase
{
    protected const PASSWORD = 'Passw0rd123';

    protected Connection $conn;
    protected BizKernel $kernel;

    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向 PostgreSQL 或 MySQL');
        }
        $this->conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        $this->resetDatabase();
        $this->kernel = BizKernel::fromConnection($this->conn);
    }

    protected function tearDown(): void
    {
        if (isset($this->conn)) {
            $this->conn->close();
        }
    }

    protected function addDept(string $name, ?int $parentId = null): int
    {
        $this->conn->insert('sand_system_dept', [
            'name' => $name,
            'parent_id' => $parentId,
            'status' => 1,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    protected function addRole(string $name, string $scope = 'self', bool $super = false): int
    {
        $this->conn->insert('sand_system_role', [
            'name' => $name,
            'code' => 'sec_' . bin2hex(random_bytes(8)),
            'data_scope' => $scope,
            'is_super' => $super ? 1 : 0,
            'status' => 1,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    protected function addUser(int $deptId, string $phone, string $nickname, bool $super = false): int
    {
        $this->conn->insert('sand_system_user', [
            'username' => 'u' . substr($phone, -9),
            'phone' => $phone,
            'nickname' => $nickname,
            'password_hash' => password_hash(self::PASSWORD, PASSWORD_ARGON2ID),
            'password_policy_tier' => 'normal',
            'is_super' => $super ? 1 : 0,
            'is_admin' => $super ? 1 : 0,
            'dept_id' => $deptId,
            'status' => 1,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    protected function attachRole(int $userId, int $roleId, bool $super = false): void
    {
        $this->conn->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $roleId]);
        if ($super) {
            $this->conn->update('sand_system_user', ['is_super' => 1, 'is_admin' => 1], ['id' => $userId]);
        }
    }

    protected function grant(int $roleId, string $permission): void
    {
        $this->conn->insert('sand_system_role_permission', [
            'role_id' => $roleId,
            'permission_code' => $permission,
        ]);
    }

    protected function actorFor(int $userId): OrgActor
    {
        $row = $this->conn->fetchAssociative(
            'SELECT id, nickname, dept_id, is_super FROM sand_system_user WHERE id = ?',
            [$userId],
        );
        self::assertIsArray($row);
        $super = self::truthy($row['is_super'] ?? null);
        $permissions = $super ? ['*'] : array_values(array_filter(array_map(
            static fn (mixed $code): ?string => is_string($code) ? $code : null,
            $this->conn->fetchFirstColumn(
                'SELECT DISTINCT rp.permission_code FROM sand_system_user_role ur'
                . ' JOIN sand_system_role r ON r.id = ur.role_id AND r.status = 1'
                . ' JOIN sand_system_role_permission rp ON rp.role_id = r.id'
                . ' WHERE ur.user_id = ?',
                [$userId],
            ),
        )));

        return new OrgActor(
            OrgSql::int($row['id'] ?? null),
            OrgSql::str($row['nickname'] ?? null),
            ($row['dept_id'] ?? null) === null ? null : OrgSql::int($row['dept_id']),
            $super,
            $permissions,
        );
    }

    protected function logins(): LoginService
    {
        return new LoginService($this->conn, $this->kernel->users);
    }

    protected function verifiedTicket(LoginService $service): string
    {
        $captcha = $service->createCaptcha();
        $raw = $this->conn->fetchOne(
            'SELECT centers_json FROM sand_system_login_captcha WHERE captcha_key = ?',
            [$captcha['captchaId']],
        );
        self::assertIsString($raw);
        $centers = json_decode($raw, true);
        self::assertIsArray($centers);
        $points = [];
        foreach ($centers as $center) {
            self::assertIsNumeric($center);
            $points[] = (int) $center;
        }
        self::assertTrue($service->verifyCaptcha($captcha['captchaId'], $points));

        return $captcha['captchaId'];
    }

    /** @param list<string> $permissions */
    protected function actor(int $userId, string $name, ?int $deptId, bool $super, array $permissions): OrgActor
    {
        return new OrgActor($userId, $name, $deptId, $super, $permissions);
    }

    protected static function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }

    private function resetDatabase(): void
    {
        $driver = (string) ($this->conn->getParams()['driver'] ?? '');
        if ($driver === 'pdo_mysql') {
            $rows = $this->conn->fetchFirstColumn(
                'SELECT table_name FROM information_schema.tables'
                . ' WHERE table_schema = DATABASE() AND table_type = \'BASE TABLE\'',
            );
            $tables = $this->systemTables($rows);
            $this->conn->executeStatement('SET FOREIGN_KEY_CHECKS=0');
            try {
                foreach ($tables as $table) {
                    $this->conn->executeStatement('TRUNCATE TABLE `' . str_replace('`', '``', $table) . '`');
                }
            } finally {
                $this->conn->executeStatement('SET FOREIGN_KEY_CHECKS=1');
            }

            return;
        }
        $rows = $this->conn->fetchFirstColumn(
            'SELECT table_name FROM information_schema.tables'
            . ' WHERE table_schema = current_schema() AND table_type = \'BASE TABLE\'',
        );
        $tables = $this->systemTables($rows);
        if ($tables === []) {
            return;
        }
        $quoted = array_map(
            static fn (string $table): string => '"' . str_replace('"', '""', $table) . '"',
            $tables,
        );
        $this->conn->executeStatement('TRUNCATE TABLE ' . implode(', ', $quoted) . ' RESTART IDENTITY CASCADE');
    }

    /**
     * @param list<mixed> $rows
     *
     * @return list<string>
     */
    private function systemTables(array $rows): array
    {
        $tables = [];
        foreach ($rows as $row) {
            if (!is_string($row) || !str_starts_with($row, 'sand_system_') || $row === 'sand_system_schema_migration') {
                continue;
            }
            $tables[] = $row;
        }
        sort($tables);

        return $tables;
    }
}
