<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver as MysqlDriver;
use Doctrine\DBAL\Driver\PDO\PgSQL\Driver as PostgresqlDriver;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Id\SnowflakeGenerator;
use Sandadmin\Infra\Id\LeasedSnowflake;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Tests\Support\FakeNodeCommand;
use Sandadmin\Tests\Support\FakeSnowflakeFactory;
use Sandadmin\Tests\Support\IdTestFactory;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Module\Lifecycle\MemorySudoStore;
use Sandadmin\Module\Lifecycle\SudoOperation;
use Sandadmin\Module\Lifecycle\SudoScope;
use Sandadmin\Module\Lifecycle\SudoService as LifecycleSudoService;
use Sandadmin\Module\Lifecycle\SudoStore;
use Sandadmin\Module\Lifecycle\SudoVerifier;
use Sandadmin\Module\Package\DbalLifecycleQueue;
use Sandadmin\Module\Package\LifecycleAuthorization;
use Sandadmin\Module\Package\LifecycleTask;
use Sandadmin\Module\Package\PackageOps;
use Sandadmin\Module\Package\PackageWriteProof;
use Sandadmin\Task\SystemClock;

/** PackageOps 落到两库时的 SQL 形状；不建真实连接，只录下 DBAL 入参。 */
final class PackageOpsDialectTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        foreach ([
            'SAND_PACKAGE_OPS',
            'DB_LEGACY_SNOWFLAKE_MODE',
            'DB_LEGACY_SNOWFLAKE_FLOOR',
            'DB_LEGACY_SNOWFLAKE_EVIDENCE',
            'DB_LEGACY_SNOWFLAKE_TABLES',
            'DB_LEGACY_SNOWFLAKE_TASK_RUN',
            'DB_LEGACY_SNOWFLAKE_DRAIN_FILE',
        ] as $name) {
            $this->envBackup[$name] = getenv($name);
        }
        putenv('SAND_PACKAGE_OPS=1');
        putenv('DB_LEGACY_SNOWFLAKE_MODE');
        putenv('DB_LEGACY_SNOWFLAKE_FLOOR');
        putenv('DB_LEGACY_SNOWFLAKE_EVIDENCE');
        putenv('DB_LEGACY_SNOWFLAKE_TABLES');
        putenv('DB_LEGACY_SNOWFLAKE_TASK_RUN');
        putenv('DB_LEGACY_SNOWFLAKE_DRAIN_FILE');
        \Sandadmin\Infra\Id\LegacyIdPolicy::resetForTests();
        SnowflakeRuntime::reset();
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
        SnowflakeRuntime::reset();
        SnowflakeRuntime::mount(FakeSnowflakeFactory::create());
    }

    /** @return iterable<string, array{string, string}> */
    public static function unexecutableWebRequests(): iterable
    {
        yield 'install' => ['install', ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN];
        yield 'upgrade' => ['upgrade', ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN];
        yield 'upgrade all' => ['upgradeAll', ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN];
        yield 'upload' => ['upload', ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN];
    }

    #[DataProvider('unexecutableWebRequests')]
    public function testUnexecutableWebRequestIsRejectedBeforeEnqueue(string $operation, string $errorCode): void
    {
        $connection = $this->sqliteConnection();
        if (in_array($operation, ['upgrade', 'upgradeAll'], true)) {
            $connection->insert('sand_system_plugin', ['code' => 'flow', 'name' => '流程审批', 'version' => '1.0.0', 'state' => 'enabled']);
        }
        $ops = new PackageOps($connection);

        $denied = match ($operation) {
            'install' => $ops->install('flow', $this->actor(), 'req'),
            'upgrade' => $ops->upgrade('flow', $this->actor(), 'req'),
            'upgradeAll' => $ops->upgradeAll($this->actor(), 'req'),
            default => $ops->upload('pack.json', '{"code":"flow"}', $this->actor(), 'req'),
        };

        self::assertSame(403, $denied['status']);
        self::assertSame($errorCode, $denied['body']['code'] ?? null);
        self::assertEquals(0, $connection->fetchOne('SELECT COUNT(*) FROM sand_system_lifecycle_request'));
    }

    public function testUninstallWithoutActiveSudoIsRejectedBeforeEnqueue(): void
    {
        $connection = $this->sqliteConnection();
        $connection->insert('sand_system_plugin', ['code' => 'flow', 'name' => '流程审批', 'version' => '1.0.0', 'state' => 'enabled']);
        $connection->executeStatement('UPDATE sand_system_session SET sudo_until_time = NULL WHERE id = 99');

        $denied = (new PackageOps($connection, $this->standingAuthorization()))->uninstall('flow', false, $this->actor(), 'req-no-sudo');

        self::assertSame(403, $denied['status']);
        self::assertSame(ErrorCodeRegistry::SUDO_REQUIRED, $denied['body']['code'] ?? null);
        self::assertEquals(0, $connection->fetchOne('SELECT COUNT(*) FROM sand_system_lifecycle_request'));
    }

    public function testStrandedUnexecutableRequestDoesNotHoldTheQueue(): void
    {
        $connection = $this->sqliteConnection();
        $connection->insert('sand_system_plugin', ['code' => 'flow', 'name' => '流程审批', 'version' => '1.0.0', 'state' => 'enabled']);
        $connection->insert('sand_system_lifecycle_request', [
            'public_id' => '33333333-3333-4333-8333-333333333333', 'kind' => 'system_upgrade', 'target_code' => 'host',
            'source' => 'official', 'state' => 'queued', 'request_id' => 'stranded', 'request_hash' => hash('sha256', 'stranded'),
        ]);

        $accepted = (new PackageOps($connection, $this->standingAuthorization()))->uninstall('flow', false, $this->actor(), 'req');

        self::assertSame(200, $accepted['status']);
        self::assertSame('failed', $connection->fetchOne("SELECT state FROM sand_system_lifecycle_request WHERE request_id = 'stranded'"));
        $claimed = (new DbalLifecycleQueue($connection))->claim('executor', 1);
        self::assertSame('plugin_uninstall', $claimed?->kind);
    }

    public function testUninstallPersistsRequestedPurgeWithoutExecutingInWeb(): void
    {
        $connection = $this->sqliteConnection();
        $connection->insert('sand_system_plugin', ['code' => 'flow', 'name' => '流程审批', 'version' => '1.0.0', 'state' => 'enabled']);

        $accepted = (new PackageOps($connection, $this->standingAuthorization()))->uninstall('flow', true, $this->actor(), 'req-mysql');

        self::assertSame(200, $accepted['status']);
        $data = $accepted['body']['data'] ?? null;
        self::assertIsArray($data);
        $publicId = $data['request_id'] ?? null;
        self::assertIsString($publicId);
        $row = $connection->fetchAssociative('SELECT * FROM sand_system_lifecycle_request WHERE public_id = ?', [$publicId]);
        self::assertIsArray($row);
        self::assertSame('plugin_uninstall', $row['kind']);
        self::assertSame('queued', $row['state']);
        self::assertTrue($row['purge_data'] === 1 || $row['purge_data'] === '1');
        self::assertSame('1.0.0', $row['from_version']);
    }

    /** 一次性 sudo 授权编号必须落 approval_id 列，session 绑定同行落库，其余绑定列不被错占。 */
    public function testUninstallWithSudoProofBindsApprovalToLifecycleRequest(): void
    {
        $connection = $this->sqliteConnection();
        $connection->insert('sand_system_plugin', ['code' => 'flow', 'name' => '流程审批', 'version' => '1.0.0', 'state' => 'enabled', 'state_version' => 4]);
        $store = new MemorySudoStore();

        $accepted = $this->sudoOps($connection, $store)
            ->uninstall('flow', false, $this->actor(), 'req-proof', $this->approvedProof($store));

        self::assertSame(200, $accepted['status']);
        $data = $accepted['body']['data'] ?? null;
        self::assertIsArray($data);
        $publicId = $data['request_id'] ?? null;
        self::assertIsString($publicId);
        $row = $connection->fetchAssociative('SELECT * FROM sand_system_lifecycle_request WHERE public_id = ?', [$publicId]);
        self::assertIsArray($row);
        self::assertEquals(123456789, $row['approval_id']);
        self::assertEquals(99, $row['session_id']);
        self::assertEquals(1, $row['authz_version']);
        self::assertEquals(4, $row['expected_state_version']);
        self::assertNull($row['reason']);
    }

    public function testUninstallRetryReturnsOriginalRequestAfterItFinished(): void
    {
        $connection = $this->sqliteConnection();
        $connection->insert('sand_system_plugin', ['code' => 'flow', 'name' => '流程审批', 'version' => '1.0.0', 'state' => 'enabled']);
        $store = new MemorySudoStore();
        $ops = $this->sudoOps($connection, $store);
        $proof = $this->approvedProof($store);
        $first = $ops->uninstall('flow', false, $this->actor(), 'req-1', $proof);
        self::assertSame(200, $first['status']);

        $queued = $ops->uninstall('flow', false, $this->actor(), 'req-2', $proof);
        $connection->update('sand_system_lifecycle_request', ['state' => 'succeeded'], ['request_id' => $proof->clientKey]);
        $connection->update('sand_system_plugin', ['state' => 'uninstalled'], ['code' => 'flow']);
        $finished = $ops->uninstall('flow', false, $this->actor(), 'req-3', $proof);
        $different = $ops->uninstall('flow', true, $this->actor(), 'req-4', $proof);

        self::assertSame($first['body']['data'] ?? null, $queued['body']['data'] ?? null);
        self::assertSame(200, $finished['status']);
        $data = $finished['body']['data'] ?? null;
        self::assertIsArray($data);
        self::assertSame('succeeded', $data['state'] ?? null);
        self::assertSame(409, $different['status']);
        self::assertSame(ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED, $different['body']['code'] ?? null);
        self::assertEquals(1, $connection->fetchOne('SELECT COUNT(*) FROM sand_system_lifecycle_request'));
    }

    public function testSudoApprovalIsReturnedWhenEnqueueIsRejected(): void
    {
        $connection = $this->sqliteConnection();
        $connection->insert('sand_system_plugin', ['code' => 'flow', 'name' => '流程审批', 'version' => '1.0.0', 'state' => 'enabled']);
        $connection->executeStatement('CREATE TABLE approval_use (token_hash VARCHAR(64))');
        $store = $this->createMock(SudoStore::class);
        $record = ['approval_id' => '5', 'expires_at' => gmdate(DATE_ATOM, time() + 300), 'consumed_at' => null] + $this->approvalScope();
        $store->method('findApproval')->willReturn($record);
        // 消费凭据的同时另一条申请抢先入队，模拟占用检查之后的竞态
        $store->method('consumeApproval')->willReturnCallback(static function (string $tokenHash) use ($connection): bool {
            $connection->insert('approval_use', ['token_hash' => $tokenHash]);
            $connection->insert('sand_system_lifecycle_request', [
                'public_id' => '44444444-4444-4444-8444-444444444444', 'kind' => 'plugin_install', 'target_code' => 'other',
                'source' => 'cli', 'state' => 'queued', 'request_id' => 'rival', 'request_hash' => hash('sha256', 'rival'),
            ]);

            return true;
        });

        $denied = $this->sudoOps($connection, $store)
            ->uninstall('flow', false, $this->actor(), 'req', new PackageWriteProof('uninstall-flow-1', '127.0.0.1', SudoScope::hashPayload([]), 'sudo_race'));

        self::assertSame(409, $denied['status']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_BUSY, $denied['body']['code'] ?? null);
        self::assertEquals(0, $connection->fetchOne('SELECT COUNT(*) FROM approval_use'));
    }

    #[DataProvider('publicIdTextCases')]
    public function testRunningUpdateSelectsPublicIdAsText(bool $mysql, string $expected): void
    {
        $connection = $this->mockConnection($mysql);
        $executedSql = null;
        $connection->expects($this->once())
            ->method('fetchAssociative')
            ->willReturnCallback(function (string $sql) use (&$executedSql): false {
                $executedSql = $sql;

                return false;
            });

        self::invokePrivate(new PackageOps($connection), 'runningUpdate', []);

        self::assertIsString($executedSql);
        self::assertStringContainsString($expected, $executedSql);
    }

    /** @return iterable<string, array{bool, string}> */
    public static function publicIdTextCases(): iterable
    {
        yield 'postgresql' => [false, 'public_id::text AS public_id'];
        yield 'mysql' => [true, 'CAST(public_id AS CHAR) AS public_id'];
    }

    public function testStorePackageMysqlUsesSnowflakeId(): void
    {
        SnowflakeRuntime::mount(new LeasedSnowflake(new SnowflakeGenerator(1), IdTestFactory::window(1), new FakeNodeCommand(), 10, getmypid() ?: 1));
        $connection = $this->mockConnection(true);
        $insert = null;
        $connection->expects($this->once())
            ->method('executeStatement')
            ->willReturnCallback(function (string $sql, array $params) use (&$insert): int {
                $insert = ['sql' => $sql, 'params' => $params];

                return 1;
            });
        $connection->expects($this->never())->method('executeQuery');

        $fileId = $this->storeInTemporaryRoot($connection);

        self::assertIsArray($insert);
        self::assertStringContainsString('id, original_name', $insert['sql']);
        self::assertStringContainsString(':id, :original_name', $insert['sql']);
        self::assertSame($fileId, $insert['params']['id'] ?? null);
        self::assertGreaterThan(0, $fileId);
    }

    public function testStorePackagePostgresqlKeepsIdentityDefault(): void
    {
        $connection = $this->mockConnection(false);
        $result = $this->createMock(Result::class);
        $result->method('fetchAssociative')->willReturn(['id' => 77]);
        $insert = null;
        $connection->expects($this->once())
            ->method('executeQuery')
            ->willReturnCallback(function (string $sql, array $params) use (&$insert, $result): Result {
                $insert = ['sql' => $sql, 'params' => $params];

                return $result;
            });

        $fileId = $this->storeInTemporaryRoot($connection);

        self::assertSame(77, $fileId);
        self::assertIsArray($insert);
        self::assertStringNotContainsString('id, original_name', $insert['sql']);
        self::assertArrayNotHasKey('id', $insert['params']);
        self::assertStringEndsWith('"id"', $insert['sql']);
    }

    private function sqliteConnection(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE sand_system_plugin ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT, code VARCHAR(64) NOT NULL, name VARCHAR(128),'
            . ' version VARCHAR(32), state VARCHAR(24) NOT NULL, state_version INTEGER NOT NULL DEFAULT 1, manifest_sha256 VARCHAR(64),'
            . ' update_time DATETIME, uninstall_time DATETIME)');
        $connection->executeStatement('CREATE TABLE sand_system_lifecycle_request ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT, public_id VARCHAR(36) NOT NULL UNIQUE,'
            . ' kind VARCHAR(32) NOT NULL, target_code VARCHAR(64) NOT NULL, from_version VARCHAR(32),'
            . ' to_version VARCHAR(32), source VARCHAR(16) NOT NULL, items TEXT, package_file_id INTEGER,'
            . ' package_sha256 VARCHAR(64), signature_key_id VARCHAR(64), payload TEXT,'
            . ' purge_data INTEGER NOT NULL DEFAULT 0, state VARCHAR(16) NOT NULL, stage VARCHAR(64),'
            . ' stage_key VARCHAR(64), progress INTEGER NOT NULL DEFAULT 0, rolled_back INTEGER NOT NULL DEFAULT 0,'
            . ' error_code VARCHAR(64), error_message TEXT, request_id VARCHAR(64) NOT NULL UNIQUE,'
            . ' request_hash VARCHAR(64), actor_type VARCHAR(16), actor_ref VARCHAR(128), executor_id VARCHAR(128),'
            . ' fence_token INTEGER, attempt_no INTEGER NOT NULL DEFAULT 0, release_id VARCHAR(64),'
            . ' previous_release_id VARCHAR(64), migration_batch_id VARCHAR(64), recovery_ref VARCHAR(255),'
            . ' recovery_required INTEGER NOT NULL DEFAULT 0, requested_by INTEGER,'
            . ' approval_id INTEGER, session_id INTEGER, authz_version INTEGER,'
            . ' expected_state_version INTEGER, reason TEXT,'
            . ' start_time DATETIME, heartbeat_time DATETIME, finish_time DATETIME)');

        $connection->executeStatement('CREATE TABLE sand_system_audit_log ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT, actor_type VARCHAR(16), actor_id INTEGER,'
            . ' actor_name VARCHAR(20), module VARCHAR(32), action VARCHAR(64), action_text VARCHAR(255),'
            . ' target_type VARCHAR(32), target_id VARCHAR(64), target_label VARCHAR(128), succeeded INTEGER,'
            . ' changes TEXT, ip VARCHAR(64), location VARCHAR(128), device_label VARCHAR(64), request_id VARCHAR(64))');

        $connection->executeStatement('CREATE TABLE sand_system_session ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL,'
            . ' revoked_time DATETIME NULL, sudo_until_time DATETIME NULL)');
        $connection->insert('sand_system_session', [
            'id' => 99,
            'user_id' => 7,
            'revoked_time' => null,
            'sudo_until_time' => '2099-01-01 00:00:00',
        ]);

        return $connection;
    }

    /** @return Connection&MockObject */
    private function mockConnection(bool $mysql): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDriver')->willReturn($mysql ? new MysqlDriver() : new PostgresqlDriver());
        $connection->method('getParams')->willReturn(['serverVersion' => $mysql ? '8.4.0' : '15.0']);

        return $connection;
    }

    /** 会话有效性判定只有两库方言写法，由集成套件覆盖；这里固定为授权仍然有效。 */
    private function standingAuthorization(): LifecycleAuthorization
    {
        return new class implements LifecycleAuthorization {
            /** @return array{user_id: int, session_id: int, authz_version: int} */
            public function snapshot(int $userId, int $sessionId): array
            {
                return ['user_id' => $userId, 'session_id' => $sessionId, 'authz_version' => 1];
            }

            public function permits(LifecycleTask $task): bool
            {
                return true;
            }
        };
    }

    private function sudoOps(Connection $connection, SudoStore $store): PackageOps
    {
        $sudo = new LifecycleSudoService($store, $this->createStub(SudoVerifier::class));

        return new PackageOps($connection, $this->standingAuthorization(), $sudo, ['127.0.0.1/32']);
    }

    private function approvedProof(MemorySudoStore $store): PackageWriteProof
    {
        $sudoToken = 'sudo_' . bin2hex(random_bytes(32));
        $store->saveApproval(
            hash('sha256', $sudoToken),
            ['approval_id' => '123456789', 'consumed_at' => null] + $this->approvalScope(),
            new \DateTimeImmutable('+300 seconds', new \DateTimeZone('UTC')),
        );

        return new PackageWriteProof('uninstall-flow-1', '127.0.0.1', SudoScope::hashPayload([]), $sudoToken);
    }

    /** @return array<string, mixed> */
    private function approvalScope(): array
    {
        return [
            'user_id' => 7,
            'session_id' => '99',
            'authz_version' => 1,
            'operation' => SudoOperation::PluginUninstall->value,
            'plugin_code' => 'flow',
            'target_version' => null,
            'package_sha256' => null,
            'request_hash' => SudoScope::hashPayload([]),
        ];
    }

    private function actor(): OrgActor
    {
        return new OrgActor(7, '超管', null, true, ['*'], 99);
    }

    private function storeInTemporaryRoot(Connection $connection): int
    {
        $root = sys_get_temp_dir() . '/sand-package-dialect-' . bin2hex(random_bytes(4));
        $oldRoot = getenv('SAND_FILE_ROOT');
        putenv('SAND_FILE_ROOT=' . $root);
        try {
            $fileId = self::invokePrivate(new PackageOps($connection), 'storePackage', ['pack.json', '{}', 7]);
        } finally {
            if ($oldRoot === false) {
                putenv('SAND_FILE_ROOT');
            } else {
                putenv('SAND_FILE_ROOT=' . $oldRoot);
            }
            foreach (glob($root . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            if (is_dir($root)) {
                rmdir($root);
            }
        }
        self::assertIsInt($fileId);

        return $fileId;
    }

    /** @param list<mixed> $args */
    private static function invokePrivate(object $object, string $method, array $args): mixed
    {
        return (new \ReflectionMethod($object, $method))->invokeArgs($object, $args);
    }
}
