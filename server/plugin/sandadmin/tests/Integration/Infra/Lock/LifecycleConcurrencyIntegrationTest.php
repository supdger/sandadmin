<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Lock;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Lock\DatabaseLeaseBackend;
use Sandadmin\Infra\Lock\DatabaseLeaseLock;
use Sandadmin\Infra\Lock\DatabaseReleaseStore;
use Sandadmin\Infra\Lock\DatabaseFlightGate;
use Sandadmin\Infra\Lock\ExecutionGrant;
use Sandadmin\Infra\Lock\ExecutorLiveness;
use Sandadmin\Infra\Lock\ExecutorProbe;
use Sandadmin\Infra\Lock\LifecycleCoordinator;
use Sandadmin\Infra\Lock\LifecycleLeasePolicy;
use Sandadmin\Infra\Lock\LockOrderGuard;
use Sandadmin\Infra\Lock\LockRegistry;
use Sandadmin\Infra\Lock\LockResource;
use Sandadmin\Infra\Lock\LockUnavailable;
use Sandadmin\Infra\Lock\MigrationLockBridge;
use Sandadmin\Infra\Lock\ReleaseSwitchLock;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationLock;

/**
 * N03 真库并发验收：真实入口争抢、幂等重放、异常接管、失权阻断终态/发布、DDL 窗口复核。
 * 需要 SAND_TEST_DB_URL 指向已按仓内迁移铺好的临时 PostgreSQL 15+/MySQL 8.4+ 数据库。
 */
final class LifecycleConcurrencyIntegrationTest extends TestCase
{
    private const TARGET_CODE = 'probe_plugin';
    private const DDL_TABLE = 'sand_lifecycle_ddl_probe';

    private static ?string $url = null;

    private ?Connection $connA = null;
    private ?Connection $connB = null;
    private ?Connection $connC = null;
    private ?Connection $connDdl = null;

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (is_string($url) && $url !== '') {
            self::$url = $url;
        }
    }

    protected function setUp(): void
    {
        if (self::$url === null) {
            self::fail('需要 SAND_TEST_DB_URL 指向临时 PostgreSQL 或 MySQL 8.4');
        }
        $params = DatabaseUrlParser::parse(self::$url);
        $this->connA = DriverManager::getConnection($params);
        $this->connB = DriverManager::getConnection($params);
        $this->connC = DriverManager::getConnection($params);
        $this->connDdl = DriverManager::getConnection($params);

        $this->connA->executeStatement('DELETE FROM sand_system_lifecycle_request');
        $this->connA->executeStatement('DELETE FROM sand_system_lock');
        $this->connA->executeStatement('DELETE FROM sand_system_plugin WHERE code = :code', ['code' => self::TARGET_CODE]);
        $this->connA->executeStatement('DROP TABLE IF EXISTS ' . self::DDL_TABLE);
    }

    protected function tearDown(): void
    {
        foreach (['connA', 'connB', 'connC', 'connDdl'] as $each) {
            if ($this->$each instanceof Connection) {
                $this->$each->close();
                $this->$each = null;
            }
        }
    }

    private function requireConnection(?Connection $conn): Connection
    {
        if (!$conn instanceof Connection) {
            self::fail('测试数据库连接未初始化');
        }

        return $conn;
    }

    private function intValue(mixed $value, string $label): int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            self::fail($label . ' 不是整数');
        }

        return (int) $value;
    }

    private function registry(): LockRegistry
    {
        return LockRegistry::fromArray([
            LifecycleLeasePolicy::LIFECYCLE_RESOURCE => ['backend' => 'database'],
            LifecycleLeasePolicy::RELEASE_RESOURCE => ['backend' => 'database'],
        ]);
    }

    private function backend(Connection $conn, string $ownerId): DatabaseLeaseBackend
    {
        return new DatabaseLeaseBackend($conn, new DatabaseLeaseLock($conn, $this->registry(), $ownerId));
    }

    private function coordinator(
        Connection $conn,
        string $ownerId,
        ?LifecycleLeasePolicy $policy = null,
    ): LifecycleCoordinator {
        return new LifecycleCoordinator(
            $this->backend($conn, $ownerId),
            $this->registry(),
            new DatabaseFlightGate($conn),
            $policy ?? LifecycleLeasePolicy::defaults(),
            new ExecutorLiveness(),
            new LockOrderGuard(),
        );
    }

    private function beginPluginGrant(LifecycleCoordinator $coordinator, string $requestId): ExecutionGrant
    {
        return $coordinator->begin(
            $requestId,
            hash('sha256', 'payload:' . $requestId),
            'cli',
            'cli:integration',
            'plugin_upgrade',
            self::TARGET_CODE,
        )->requireGrant();
    }

    private function isMysql(): bool
    {
        self::assertNotNull($this->connA);

        return MigrationDialect::fromConnection($this->connA) === MigrationDialect::Mysql;
    }

    private function ageLifecycleLock(): void
    {
        self::assertNotNull($this->connA);
        $this->connA->executeStatement(
            'UPDATE sand_system_lock SET update_time = :past, expire_time = :soon WHERE lock_key = :key',
            [
                'past' => '2020-01-01 00:00:00.000',
                'soon' => '2020-01-01 00:00:01.000',
                'key' => LifecycleLeasePolicy::LIFECYCLE_RESOURCE,
            ],
        );
    }

    private function takeoverProbe(string $ownerId, int $fenceToken): ExecutorProbe
    {
        return new ExecutorProbe(
            ownerId: $ownerId,
            fenceToken: $fenceToken,
            leaseExpired: true,
            heartbeatAgeMs: 35000,
            processAlive: false,
            sessionActive: false,
            migrationHeld: false,
            releaseInFlight: false,
        );
    }

    /** @return array<string, mixed> */
    private function requestRow(string $requestId): array
    {
        self::assertNotNull($this->connA);
        $row = $this->connA->fetchAssociative(
            'SELECT state, fence_token, executor_id FROM sand_system_lifecycle_request WHERE request_id = :request_id',
            ['request_id' => $requestId],
        );
        self::assertIsArray($row);

        return $row;
    }

    private function insertPluginRow(): void
    {
        self::assertNotNull($this->connA);
        $this->connA->executeStatement(
            'INSERT INTO sand_system_plugin (code, name, version, host_constraint, manifest_sha256, state)'
            . ' VALUES (:code, :name, :version, :host_constraint, :manifest, :state)',
            [
                'code' => self::TARGET_CODE,
                'name' => '并发探针插件',
                'version' => '1.0.0',
                'host_constraint' => '^1.0',
                'manifest' => hash('sha256', 'probe-plugin-manifest'),
                'state' => 'installed',
            ],
        );
    }

    /** @return array<string, mixed> */
    private function pluginRow(): array
    {
        self::assertNotNull($this->connA);
        $row = $this->connA->fetchAssociative(
            'SELECT active_release_id, state_version FROM sand_system_plugin WHERE code = :code',
            ['code' => self::TARGET_CODE],
        );
        self::assertIsArray($row);

        return $row;
    }

    private function createDdlProbeTable(): void
    {
        self::assertNotNull($this->connDdl);
        $this->connDdl->executeStatement('CREATE TABLE ' . self::DDL_TABLE . ' (id bigint NOT NULL PRIMARY KEY)');
    }

    private function sleepInDatabase(Connection $conn, float $seconds): void
    {
        if ($this->isMysql()) {
            $conn->executeQuery('SELECT SLEEP(' . number_format($seconds, 1, '.', '') . ')')->fetchOne();

            return;
        }
        $conn->executeQuery('SELECT pg_sleep(' . number_format($seconds, 1, '.', '') . ')')->fetchOne();
    }

    public function testRealConcurrentEntryCompetitionUsesDatabaseConstraints(): void
    {
        self::assertIsString(self::$url);
        $worker = __DIR__ . '/lifecycle-entry-worker.php';
        self::assertFileExists($worker);

        $processes = [];
        $pipesMap = [];
        for ($i = 0; $i < 8; $i++) {
            $requestId = 'race-req-' . $i;
            $source = $i % 2 === 0 ? 'cli' : 'official';
            $actorRef = $i % 2 === 0 ? 'cli:race-' . $i : 'user:race-' . $i;
            $ownerId = str_repeat((string) $i, 32);
            $command = [
                PHP_BINARY,
                $worker,
                self::$url,
                $requestId,
                hash('sha256', 'race-payload-' . $i),
                $source,
                $actorRef,
                $ownerId,
            ];
            $pipes = [];
            $process = proc_open($command, [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes);
            self::assertIsResource($process);
            $processes[$i] = $process;
            $pipesMap[$i] = $pipes;
        }

        $granted = 0;
        $rejected = 0;
        for ($i = 0; $i < 8; $i++) {
            $stdout = trim((string) stream_get_contents($pipesMap[$i][1]));
            $stderr = trim((string) stream_get_contents($pipesMap[$i][2]));
            fclose($pipesMap[$i][1]);
            fclose($pipesMap[$i][2]);
            $exitCode = proc_close($processes[$i]);
            self::assertSame(0, $exitCode, '竞争子进程失败：' . $stderr);
            if (str_starts_with($stdout, 'granted:')) {
                $granted++;
                continue;
            }
            if (in_array($stdout, ['single_flight_busy', 'lease_busy'], true)) {
                $rejected++;
                continue;
            }
            self::fail('未知竞争结果：stdout=' . $stdout . ' stderr=' . $stderr);
        }

        self::assertSame(1, $granted, '真实数据库约束下必须且只能有一个入口胜出');
        self::assertSame(7, $rejected, '其余入口必须立即拒绝，不排队');
        self::assertNotNull($this->connA);
        $active = $this->connA->fetchOne(
            "SELECT COUNT(*) FROM sand_system_lifecycle_request WHERE state IN ('queued', 'running')",
        );
        self::assertSame(1, $this->intValue($active, '活动申请计数'));
    }

    public function testIdempotentReplayReturnsOriginalTicketWithoutSecondLease(): void
    {
        self::assertNotNull($this->connA);
        self::assertNotNull($this->connB);
        $ownerA = str_repeat('a', 32);
        $ownerB = str_repeat('b', 32);
        $coordA = $this->coordinator($this->connA, $ownerA);
        $coordB = $this->coordinator($this->connB, $ownerB);

        $first = $coordA->begin(
            'idem-req-1',
            hash('sha256', 'same-payload'),
            'official',
            'user:1',
            'plugin_upgrade',
            self::TARGET_CODE,
        );
        $grant = $first->requireGrant();
        $fenceBefore = $grant->fenceToken();

        $replay = $coordB->begin(
            'idem-req-1',
            hash('sha256', 'same-payload'),
            'official',
            'user:1',
            'plugin_upgrade',
            self::TARGET_CODE,
        );
        self::assertTrue($replay->idempotentHit());
        self::assertSame($grant->ticket->requestId, $replay->ticket->requestId);
        try {
            $replay->requireGrant();
            self::fail('幂等重放不得返回第二份执行授权');
        } catch (LockUnavailable $error) {
            self::assertSame('idempotent_replay', $error->reason());
        }

        $lockRow = $this->connA->fetchAssociative(
            'SELECT owner_id, fence_token FROM sand_system_lock WHERE lock_key = :key',
            ['key' => LifecycleLeasePolicy::LIFECYCLE_RESOURCE],
        );
        self::assertIsArray($lockRow);
        self::assertSame($ownerA, $lockRow['owner_id']);
        self::assertSame($fenceBefore, $this->intValue($lockRow['fence_token'], '锁 fence'));

        $coordA->complete($grant, 'succeeded');
        $terminalReplay = $coordB->begin(
            'idem-req-1',
            hash('sha256', 'same-payload'),
            'official',
            'user:1',
            'plugin_upgrade',
            self::TARGET_CODE,
        );
        self::assertTrue($terminalReplay->idempotentHit());
        self::assertSame('succeeded', $terminalReplay->ticket->state);
    }

    public function testLeaseGrantFailureCompensatesNewClaimInRealDatabase(): void
    {
        $connA = $this->requireConnection($this->connA);
        $connC = $this->requireConnection($this->connC);
        $blockingOwner = str_repeat('c', 32);
        $blockingLock = new DatabaseLeaseLock($connC, $this->registry(), $blockingOwner);
        $resource = LockResource::create(
            LifecycleLeasePolicy::LIFECYCLE_RESOURCE,
            LockResource::BACKEND_DATABASE,
        );
        $blockingLease = $blockingLock->acquire($resource);
        self::assertNotNull($blockingLease);

        $coord = $this->coordinator($connA, str_repeat('a', 32));
        try {
            $coord->begin(
                'compensate-req-1',
                hash('sha256', 'compensate-payload'),
                'official',
                'user:1',
                'plugin_upgrade',
                self::TARGET_CODE,
            );
            self::fail('执行租约已被占用时入口必须立即拒绝');
        } catch (LockUnavailable $error) {
            self::assertSame('lease_busy', $error->reason());
        }

        $row = $connA->fetchAssociative(
            'SELECT request_id FROM sand_system_lifecycle_request WHERE request_id = :request_id',
            ['request_id' => 'compensate-req-1'],
        );
        self::assertFalse($row, '授予失败后的补偿不得留下未绑定申请堵死后续入口');
        $blockingLock->release($blockingLease);
    }

    public function testTakeoverIsAtomicAndStaleExecutorCannotCommitTerminalState(): void
    {
        self::assertNotNull($this->connA);
        self::assertNotNull($this->connB);
        $ownerA = str_repeat('a', 32);
        $ownerB = str_repeat('b', 32);
        $coordA = $this->coordinator($this->connA, $ownerA);
        $coordB = $this->coordinator($this->connB, $ownerB);

        $oldGrant = $this->beginPluginGrant($coordA, 'takeover-req-1');
        self::assertSame(1, $oldGrant->fenceToken());
        $this->ageLifecycleLock();

        $freshGrant = $coordB->takeover(
            $oldGrant->ticket,
            $this->takeoverProbe($ownerA, $oldGrant->fenceToken()),
        );
        self::assertSame($oldGrant->fenceToken() + 1, $freshGrant->fenceToken());
        $bound = $this->requestRow('takeover-req-1');
        self::assertSame('running', $bound['state']);
        self::assertSame($freshGrant->fenceToken(), $this->intValue($bound['fence_token'], '申请单 fence'));
        self::assertSame($ownerB, $bound['executor_id']);

        try {
            $coordA->complete($oldGrant, 'succeeded');
            self::fail('失权旧执行器不得提交终态');
        } catch (LockUnavailable $error) {
            self::assertContains($error->reason(), ['expired', 'fence_mismatch', 'session_mismatch']);
        }
        $stillOpen = $this->requestRow('takeover-req-1');
        self::assertSame('running', $stillOpen['state'], '失权终态写入必须随事务整体回滚');

        $coordB->complete($freshGrant, 'succeeded');
        self::assertSame('succeeded', $this->requestRow('takeover-req-1')['state']);
    }

    public function testReleaseSwitchAndVersionUpdateStayInsideLeaseCriticalSection(): void
    {
        self::assertNotNull($this->connA);
        self::assertNotNull($this->connB);
        $connA = $this->requireConnection($this->connA);
        $connB = $this->requireConnection($this->connB);
        $this->insertPluginRow();
        $ownerA = str_repeat('a', 32);
        $ownerB = str_repeat('b', 32);
        $backendA = $this->backend($connA, $ownerA);
        $coordA = $this->coordinator($connA, $ownerA);
        $coordB = $this->coordinator($connB, $ownerB);
        $grantA = $this->beginPluginGrant($coordA, 'release-req-1');

        $storeA = new DatabaseReleaseStore($connA, self::TARGET_CODE);
        $releaseLockA = new ReleaseSwitchLock($storeA, $backendA, 'pub-a', '/srv/assembly/public');
        $coordA->activateRelease($grantA, $releaseLockA, '/srv/assembly/releases/rel-1', null, 'rel-1');
        $afterFirst = $this->pluginRow();
        self::assertSame('rel-1', $afterFirst['active_release_id']);

        $this->ageLifecycleLock();
        $freshGrant = $coordB->takeover(
            $grantA->ticket,
            $this->takeoverProbe($ownerA, $grantA->fenceToken()),
        );
        self::assertSame($grantA->fenceToken() + 1, $freshGrant->fenceToken());

        try {
            $coordA->activateRelease($grantA, $releaseLockA, '/srv/assembly/releases/rel-stale', 'rel-1', 'rel-stale');
            self::fail('失权旧执行器不得切换发布');
        } catch (LockUnavailable $error) {
            self::assertContains($error->reason(), ['expired', 'fence_mismatch', 'stale_fence']);
        }
        $afterStale = $this->pluginRow();
        self::assertSame('rel-1', $afterStale['active_release_id']);
        self::assertSame($afterFirst['state_version'], $afterStale['state_version'], '失权切换不得推进版本号');

        $coordB->complete($freshGrant, 'succeeded');
    }

    public function testShortDdlPassesAfterPhysicalDialectAndOpenIntentRecheck(): void
    {
        self::assertNotNull($this->connA);
        self::assertNotNull($this->connC);
        $connA = $this->requireConnection($this->connA);
        $connC = $this->requireConnection($this->connC);
        $this->createDdlProbeTable();
        $coord = $this->coordinator($connA, str_repeat('a', 32));
        $grant = $this->beginPluginGrant($coord, 'ddl-ok-req-1');
        $migrationGate = new MigrationLockBridge($connC, 'host');
        $expectedDialect = $this->isMysql() ? MigrationDialect::Mysql : MigrationDialect::Postgres;

        $result = $coord->runMigration(
            $grant,
            $migrationGate,
            function (Connection $migrationConn) use ($migrationGate, $connC): string {
                self::assertSame($connC, $migrationConn, '迁移回调必须收到持有 L3 锁的同一连接对象');
                $dialect = $migrationGate->dialect();
                $before = MigrationLock::physicalSessionId($migrationConn, $dialect);
                $migrationConn->executeStatement(
                    'ALTER TABLE ' . self::DDL_TABLE . ' ADD COLUMN short_probe_col int NULL',
                );
                $after = MigrationLock::physicalSessionId($migrationConn, $dialect);
                self::assertSame($before, $after, 'DDL 前后必须是同一物理会话');

                return $dialect->value . ':' . $after;
            },
        );

        self::assertStringStartsWith($expectedDialect->value . ':', $result);
        self::assertFalse($migrationGate->isHeld());
        $coord->complete($grant, 'succeeded');
        self::assertSame('succeeded', $this->requestRow('ddl-ok-req-1')['state']);
    }

    public function testLongDdlWindowExpiresLeaseAndBlocksFurtherCommit(): void
    {
        self::assertNotNull($this->connA);
        self::assertNotNull($this->connC);
        $connA = $this->requireConnection($this->connA);
        $connC = $this->requireConnection($this->connC);
        $this->createDdlProbeTable();
        $policy = new LifecycleLeasePolicy(
            ttlMs: 5000,
            renewIntervalMs: 1000,
            heartbeatIntervalMs: 1000,
            heartbeatWarnMs: 2000,
            migrationWaitMs: 1000,
            allowQueue: false,
        );
        $coord = $this->coordinator($connA, str_repeat('a', 32), $policy);
        $grant = $this->beginPluginGrant($coord, 'ddl-long-req-1');
        $migrationGate = new MigrationLockBridge($connC, 'host');

        try {
            $coord->runMigration(
                $grant,
                $migrationGate,
                function (Connection $migrationConn) use ($connC): string {
                    self::assertSame($connC, $migrationConn, '长 DDL 必须使用持有 L3 锁的同一连接对象');
                    $migrationConn->executeStatement(
                        'ALTER TABLE ' . self::DDL_TABLE . ' ADD COLUMN long_probe_col int NULL',
                    );
                    $this->sleepInDatabase($migrationConn, 5.5);

                    return 'ddl_landed';
                },
            );
            self::fail('超过租约 TTL 的长 DDL 返回后必须阻断后续流程');
        } catch (LockUnavailable $error) {
            self::assertSame('expired', $error->reason());
        }

        self::assertFalse($migrationGate->isHeld());
        $open = $this->requestRow('ddl-long-req-1');
        self::assertSame('running', $open['state'], 'DDL 已耗时落地也不许把申请单写成成功');
        try {
            $coord->complete($grant, 'succeeded');
            self::fail('长 DDL 后失权执行器不得补写成功终态');
        } catch (LockUnavailable $error) {
            self::assertSame('expired', $error->reason());
        }
        self::assertSame('running', $this->requestRow('ddl-long-req-1')['state']);
    }
}
