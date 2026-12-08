<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Ai;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Ai\DatabasePermissionProbe;
use Sandadmin\Infra\Db\DatabaseUrlParser;

/** 单组织权限探针真实库验证：组织边界、启用状态、角色权限与超级管理员。 */
final class DatabasePermissionProbeTest extends TestCase
{
    public function testProbeChecksOrgActorAndPermission(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            throw new \RuntimeException('integration 套件必须有 SAND_TEST_DB_URL');
        }
        $conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        $suffix = bin2hex(random_bytes(4));
        $deptId = 0;
        $roleId = 0;
        $userId = 0;
        $superId = 0;
        try {
            $conn->insert('sand_system_dept', ['name' => 'ai' . $suffix]);
            $deptId = (int) $conn->lastInsertId();
            $conn->insert('sand_system_role', ['name' => 'ai' . $suffix, 'code' => 'ai_' . $suffix, 'data_scope' => 'all']);
            $roleId = (int) $conn->lastInsertId();
            $phoneBase = random_int(10000000, 99999999) * 10;
            $userId = $this->addUser($conn, $deptId, false, $phoneBase);
            $superId = $this->addUser($conn, $deptId, true, $phoneBase + 1);
            $conn->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $roleId]);
            $conn->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => 'ai:tool:run']);
            $probe = new DatabasePermissionProbe($conn);

            self::assertTrue($probe->inOrg(1, $userId));
            self::assertFalse($probe->inOrg(2, $userId));
            self::assertTrue($probe->hasPermission(1, $userId, 'ai:tool:run'));
            self::assertFalse($probe->hasPermission(1, $userId, 'ai:tool:write'));
            self::assertFalse($probe->hasPermission(2, $userId, 'ai:tool:run'));
            $conn->update('sand_system_user', ['status' => 2], ['id' => $userId]);
            self::assertFalse($probe->inOrg(1, $userId));
            self::assertFalse($probe->hasPermission(1, $userId, 'ai:tool:run'));
            $conn->update('sand_system_user', ['status' => 1], ['id' => $userId]);
            $conn->update('sand_system_role', ['status' => 2], ['id' => $roleId]);
            self::assertFalse($probe->hasPermission(1, $userId, 'ai:tool:run'));
            $conn->update('sand_system_role', ['status' => 1], ['id' => $roleId]);
            self::assertTrue($probe->hasPermission(1, $superId, 'ai:tool:write'));
        } finally {
            foreach ([$userId, $superId] as $id) {
                if ($id > 0) {
                    $conn->delete('sand_system_user', ['id' => $id]);
                }
            }
            if ($roleId > 0) {
                $conn->delete('sand_system_role', ['id' => $roleId]);
            }
            if ($deptId > 0) {
                $conn->delete('sand_system_dept', ['id' => $deptId]);
            }
            $conn->close();
        }
    }

    private function addUser(\Doctrine\DBAL\Connection $conn, int $deptId, bool $super, int $phoneTail): int
    {
        $conn->insert('sand_system_user', [
            'phone' => '19' . str_pad((string) $phoneTail, 9, '0', STR_PAD_LEFT),
            'nickname' => $super ? 'AI超管' : 'AI用户',
            'password_hash' => 'argon2id$test',
            'dept_id' => $deptId,
            'is_super' => $super ? 1 : 0,
            'status' => 1,
        ]);

        return (int) $conn->lastInsertId();
    }
}
