<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Org;

use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgIdempotency;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Org\RoleService;

/** 双连接并发交错验收：锁内重验后，慢事务提交不能让并发事务用旧版本覆盖授权。 */
final class RoleConcurrencyTest extends OrgCase
{
    public function testInterleavedSavePermissionsCannotOverwriteCommittedVersion(): void
    {
        [$actor, $roleId] = $this->actorAndRole();
        $service = $this->roles();
        $baseVersion = OrgSql::int($this->conn->fetchOne('SELECT authz_version FROM sand_system_role WHERE id = ?', [$roleId]));

        $this->conn->beginTransaction();
        $service->savePermissions($roleId, [
            'data_scope' => 'self',
            'dept_ids' => [],
            'permission_codes' => ['system:user:index'],
            'base_version' => $baseVersion,
        ], $actor, 'req-role-race-first', '127.0.0.1', null);
        self::assertTrue($this->conn->isTransactionActive(), '测试必须把第一笔写保持在未提交交错窗口内');

        $child = $this->spawnRoleProcess('save', $roleId, $baseVersion, $actor->userId);
        usleep(500000);
        self::assertTrue($this->processRunning($child), '第二连接应在第一连接持锁期间仍处于交错状态');
        $this->conn->commit();
        $result = $this->finishProcess($child);

        self::assertStringContainsString('STALE_VERSION', $result['stderr']);
        self::assertSame(['system:user:index'], $this->permissionCodes($roleId));
        self::assertSame($baseVersion + 1, OrgSql::int($this->conn->fetchOne(
            'SELECT authz_version FROM sand_system_role WHERE id = ?',
            [$roleId],
        )));
    }

    public function testInterleavedRemoveCannotDeleteWithStaleRowShape(): void
    {
        [$actor, $roleId] = $this->actorAndRole();
        $service = $this->roles();

        $this->conn->beginTransaction();
        $service->remove($roleId, null, $actor, 'req-role-race-remove-first', '127.0.0.1', null);
        self::assertTrue($this->conn->isTransactionActive(), '测试必须把第一笔删除保持在未提交交错窗口内');

        $child = $this->spawnRoleProcess('remove', $roleId, 0, $actor->userId);
        usleep(500000);
        self::assertTrue($this->processRunning($child), '第二连接应在第一连接持锁期间仍处于交错状态');
        $this->conn->commit();
        $result = $this->finishProcess($child);

        self::assertStringContainsString('NOT_FOUND', $result['stderr']);
        self::assertSame(0, OrgSql::int($this->conn->fetchOne('SELECT COUNT(*) FROM sand_system_role WHERE id = ?', [$roleId])));
    }

    public function testAdminPermissionUpgradeRecalculatesMfaPolicyAndRestrictsOldSessions(): void
    {
        [$actor, $roleId] = $this->actorAndRole();
        $deptId = $this->addDept('强制 MFA 部');
        $userId = $this->addUser($deptId, '13712000002', '待升级用户');
        $this->conn->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $roleId]);
        $this->conn->insert('sand_system_session', [
            'user_id' => $userId,
            'token_hash' => hash('sha256', 'role-upgrade-session'),
            'auth_method' => 'password',
            'ip' => '127.0.0.1',
            'expire_time' => gmdate('Y-m-d H:i:s', time() + 3600),
        ]);
        $baseVersion = OrgSql::int($this->conn->fetchOne('SELECT authz_version FROM sand_system_role WHERE id = ?', [$roleId]));

        $this->roles()->savePermissions($roleId, [
            'data_scope' => 'self',
            'dept_ids' => [],
            'permission_codes' => ['system:user:create'],
            'base_version' => $baseVersion,
        ], $actor, 'req-role-mfa-upgrade', '127.0.0.1', null);

        $isAdmin = $this->conn->fetchOne('SELECT is_admin FROM sand_system_user WHERE id = ?', [$userId]);
        self::assertContains($isAdmin, [true, 1, '1', 't']);
        self::assertSame('mfa_enroll', $this->conn->fetchOne(
            'SELECT access_scope FROM sand_system_session WHERE token_hash = ?',
            [hash('sha256', 'role-upgrade-session')],
        ));
    }

    /** @return array{0: OrgActor, 1: int} */
    private function actorAndRole(): array
    {
        $deptId = $this->addDept('并发部门');
        $actorId = $this->addUser($deptId, '13712000001', '并发操作人');
        $this->conn->executeStatement('UPDATE sand_system_user SET is_super = ? WHERE id = ?', [true, $actorId]);
        $roleId = $this->addRole('并发角色', 'self');

        return [new OrgActor($actorId, '并发操作人', $deptId, true, ['*']), $roleId];
    }

    private function roles(): RoleService
    {
        return new RoleService($this->conn, new OrgAudit($this->conn), new OrgIdempotency(null));
    }

    /**
     * @return array{process: resource, pipes: array<int, resource>, file: string}
     */
    private function spawnRoleProcess(string $action, int $roleId, int $baseVersion, int $actorId): array
    {
        $serverRoot = dirname(__DIR__, 4);
        $script = $this->processScript($serverRoot, $action, $roleId, $baseVersion, $actorId);
        $file = tempnam(sys_get_temp_dir(), 'sand-role-race-');
        if ($file === false || file_put_contents($file, $script) === false) {
            self::fail('无法写并发验收子进程脚本');
        }
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, $file],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $serverRoot,
        );
        if (!is_resource($process)) {
            self::fail('无法启动第二数据库连接子进程');
        }
        fclose($pipes[0]);

        return ['process' => $process, 'pipes' => $pipes, 'file' => $file];
    }

    /** @param array{process: resource, pipes: array<int, resource>, file: string} $child */
    private function processRunning(array $child): bool
    {
        $status = proc_get_status($child['process']);

        return $status['running'] === true;
    }

    /**
     * @param array{process: resource, pipes: array<int, resource>, file: string} $child
     * @return array{stdout: string, stderr: string, exit_code: int}
     */
    private function finishProcess(array $child): array
    {
        $stdout = stream_get_contents($child['pipes'][1]);
        $stderr = stream_get_contents($child['pipes'][2]);
        fclose($child['pipes'][1]);
        fclose($child['pipes'][2]);
        $exitCode = proc_close($child['process']);
        @unlink($child['file']);

        return [
            'stdout' => is_string($stdout) ? $stdout : '',
            'stderr' => is_string($stderr) ? $stderr : '',
            'exit_code' => $exitCode,
        ];
    }

    private function processScript(string $serverRoot, string $action, int $roleId, int $baseVersion, int $actorId): string
    {
        $autoload = var_export($serverRoot . '/vendor/autoload.php', true);
        $call = $action === 'save'
            ? "\$service->savePermissions({$roleId}, ['data_scope' => 'self', 'dept_ids' => [], 'permission_codes' => ['system:user:delete'], 'base_version' => {$baseVersion}], \$actor, 'req-role-race-second', '127.0.0.1', null);"
            : "\$service->remove({$roleId}, null, \$actor, 'req-role-race-second', '127.0.0.1', null);";

        return <<<PHP
<?php
declare(strict_types=1);
require {$autoload};

use Doctrine\\DBAL\\DriverManager;
use Sandadmin\\Infra\\Db\\DatabaseUrlParser;
use Sandadmin\\Module\\Org\\OrgActor;
use Sandadmin\\Module\\Org\\OrgAudit;
use Sandadmin\\Module\\Org\\OrgException;
use Sandadmin\\Module\\Org\\OrgIdempotency;
use Sandadmin\\Module\\Org\\RoleService;

\$url = getenv('SAND_TEST_DB_URL');
if (!is_string(\$url) || \$url === '') {
    fwrite(STDERR, 'missing-db-url');
    exit(2);
}
\$connection = DriverManager::getConnection(DatabaseUrlParser::parse(\$url));
\$actor = new OrgActor({$actorId}, '并发操作人', null, true, ['*']);
\$service = new RoleService(\$connection, new OrgAudit(\$connection), new OrgIdempotency(null));
try {
    {$call}
    echo 'unexpected-success';
    exit(0);
} catch (OrgException \$error) {
    fwrite(STDERR, \$error->errorCode);
    exit(42);
} catch (Throwable \$error) {
    fwrite(STDERR, \$error::class . ':' . \$error->getMessage());
    exit(2);
}
PHP;
    }

    /** @return list<string> */
    private function permissionCodes(int $roleId): array
    {
        $codes = [];
        foreach ($this->conn->iterateColumn(
            'SELECT permission_code FROM sand_system_role_permission WHERE role_id = ? ORDER BY permission_code',
            [$roleId],
        ) as $code) {
            if (is_string($code)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }
}
