<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Module\Package\AssemblyPort;
use Sandadmin\Module\Package\AssemblyReceipt;
use Sandadmin\Module\Package\ContractAssemblyPort;
use Sandadmin\Module\Package\DbalLifecycleQueue;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\LifecycleException;
use Sandadmin\Module\Package\LifecycleTask;
use Sandadmin\Module\Package\LifecycleLockGuard;
use Sandadmin\Module\Package\LifecycleQueue;
use Sandadmin\Module\Package\LifecycleRegistry;
use Sandadmin\Module\Package\LifecycleRequestBinding;
use Sandadmin\Module\Package\MemoryLeasePort;
use Sandadmin\Module\Package\MemoryLifecycleQueue;
use Sandadmin\Module\Package\MemoryPluginRegistry;
use Sandadmin\Module\Package\MigrationPort;
use Sandadmin\Module\Package\MigrationReceipt;
use Sandadmin\Module\Package\OwnershipRecord;
use Sandadmin\Module\Package\PackageExecutor;
use Sandadmin\Module\Package\PackageJournal;
use Sandadmin\Module\Package\PluginDatabaseFacts;
use Sandadmin\Module\Package\PluginNamingGuard;
use Sandadmin\Module\Package\PluginState;
use Sandadmin\Tests\Support\FileKit;
use Sandadmin\Tests\Support\NoopMigrationPort;
use Sandadmin\Tests\Support\PackageKit;
use Sandadmin\Tests\Support\PackageSigningKit;
use Sandadmin\Tests\Support\PluginLedgerSchema;

/**
 * N07 唯一生命周期执行器全链路与故障注入测试：
 * 覆盖 7 态迁移、0 延迟停用、保留数据重装、冻结锁顺序、租约丢失、
 * MySQL/PG 双库失败边界、统一申请认领、离线受控清理与 CLI 状态一致性。
 */
final class LifecycleExecutorFaultTest extends TestCase
{
    private string $dir = '';

    private string $repoDir = '';

    protected function setUp(): void
    {
        $this->dir = FileKit::scratchRoot();
        $this->repoDir = $this->dir . '/repo';
        foreach (['contract', 'server/plugin', 'server/plugin/sandadmin/config', 'work'] as $sub) {
            if (!mkdir($this->repoDir . '/' . $sub, 0755, true) && !is_dir($this->repoDir . '/' . $sub)) {
                self::fail('无法创建临时仓目录 ' . $sub);
            }
        }
        if (!copy(PackageKit::repoRoot() . '/contract/openapi.yaml', $this->repoDir . '/contract/openapi.yaml')) {
            self::fail('无法复制宿主契约');
        }
        foreach (['package-trust-root.json', 'package-trust-test-keys.json'] as $trustFile) {
            if (!copy(PackageKit::repoRoot() . '/server/plugin/sandadmin/config/' . $trustFile, $this->repoDir . '/server/plugin/sandadmin/config/' . $trustFile)) {
                self::fail('无法复制信任配置');
            }
        }
        file_put_contents($this->manifestPath(), '{"build_kind":"development"}');
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            FileKit::removeTree($this->dir);
            $this->dir = '';
        }
    }

    public function testFullLifecycleAndZeroDelayDisable(): void
    {
        $registry = new MemoryPluginRegistry();
        $migration = $this->makeFakeMigration('pgsql', 'db:pg-main');
        $executor = $this->makeExecutor($registry, migrationPort: $migration);

        // 1. 安装后默认落 disabled（已装但不可执行）
        $installed = $executor->install($this->zip('hello', 'sand-hello'), null, allowUnsigned: true);
        self::assertSame('ok', $installed['result'], implode("\n", $installed['problems']));
        self::assertSame('disabled', $installed['state'] ?? null);
        self::assertSame('0.1.0', $registry->installedVersion('sand-hello'));
        self::assertNull($registry->enabledVersion('sand-hello'));
        self::assertFalse($registry->isExecutable('sand-hello'));
        self::assertCount(1, $registry->ownedObjects('sand-hello'));

        // 验证冻结锁顺序：L2 -> L3 -> release L3 -> L4 -> verify L2 -> release L2
        $trace = $executor->lastLockTrace();
        $l2Acquire = array_search('acquire:L2:1', $trace, true);
        $l3Acquire = array_search('acquire:L3', $trace, true);
        $l3Release = array_search('release:L3', $trace, true);
        $l4Acquire = array_search('acquire:L4', $trace, true);
        $l4Release = array_search('release:L4', $trace, true);
        $l2Release = array_search('release:L2:1', $trace, true);
        self::assertIsInt($l2Acquire);
        self::assertIsInt($l3Acquire);
        self::assertIsInt($l3Release);
        self::assertIsInt($l4Acquire);
        self::assertIsInt($l4Release);
        self::assertIsInt($l2Release);
        self::assertTrue($l2Acquire < $l3Acquire && $l3Acquire < $l3Release && $l3Release < $l4Acquire && $l4Acquire < $l4Release && $l4Release < $l2Release);

        // 2. 启用后立即可执行
        $enabled = $executor->enable('sand-hello');
        self::assertSame('ok', $enabled['result']);
        self::assertSame('0.1.0', $registry->enabledVersion('sand-hello'));
        self::assertTrue($registry->isExecutable('sand-hello'));
        $recordBefore = $registry->pluginRecord('sand-hello');
        self::assertNotNull($recordBefore);
        $verBefore = $recordBefore->stateVersion;

        // 3. 升级保留 enabled 原态，且禁止降级
        $upgraded = $executor->upgrade($this->zip('hello-up', 'sand-hello', ['version' => '0.2.0']), null, allowUnsigned: true);
        self::assertSame('ok', $upgraded['result'], implode("\n", $upgraded['problems']));
        self::assertSame('enabled', $upgraded['state'] ?? null);
        self::assertSame('0.2.0', $registry->enabledVersion('sand-hello'));

        $downgrade = $executor->upgrade($this->zip('hello-down', 'sand-hello', ['version' => '0.1.0']), null, allowUnsigned: true);
        self::assertSame('failed', $downgrade['result']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_DOWNGRADE_FORBIDDEN, $downgrade['error_code']);

        // 4. 停用后 0 延迟撤销执行资格，但 installedVersion 仍为 0.2.0
        $disabled = $executor->disable('sand-hello');
        self::assertSame('ok', $disabled['result']);
        self::assertFalse($registry->isExecutable('sand-hello'));
        self::assertNull($registry->enabledVersion('sand-hello'));
        self::assertSame('0.2.0', $registry->installedVersion('sand-hello'));
        $recordAfter = $registry->pluginRecord('sand-hello');
        self::assertNotNull($recordAfter);
        self::assertGreaterThan($verBefore, $recordAfter->stateVersion);

        // 5. 卸载永远保留数据表，对象所有权转为 retained
        $uninstalled = $executor->uninstall('sand-hello', 'keep');
        self::assertSame('ok', $uninstalled['result'], implode("\n", $uninstalled['problems']));
        self::assertFalse($uninstalled['data_removed']);
        self::assertSame(PluginState::Uninstalled, $registry->pluginRecord('sand-hello')?->state);
        self::assertSame(OwnershipRecord::STATE_RETAINED, $registry->ownedObjects('sand-hello')[0]->ownershipState);

        // 6. 保留数据重装：校验所有权后重新安装并恢复所有权为 active
        $reinstalled = $executor->install($this->zip('hello-re', 'sand-hello', ['version' => '0.2.0']), null, allowUnsigned: true);
        self::assertSame('ok', $reinstalled['result'], implode("\n", $reinstalled['problems']));
        $reinstalledRecord = $registry->pluginRecord('sand-hello');
        self::assertSame(PluginState::Disabled, $reinstalledRecord->state);
        self::assertSame(OwnershipRecord::STATE_ACTIVE, $registry->ownedObjects('sand-hello')[0]->ownershipState);
    }

    public function testInstallAndEnableKeepsDisabledWhenSecondStepFails(): void
    {
        $registry = new MemoryPluginRegistry();
        $executor = $this->makeExecutor($registry);

        // 先装依赖包（停用态），再 installAndEnable 依赖它的插件：安装成功但启用因依赖未启用失败
        $depInstall = $executor->install($this->zip('dep', 'sand-dep'), null, allowUnsigned: true);
        self::assertSame('ok', $depInstall['result'], implode("\n", $depInstall['problems']));

        $result = $executor->installAndEnable(
            $this->zip('app', 'sand-app', ['requires' => ['sand-dep' => '0.1.0,0.9.0']]),
            null,
            allowUnsigned: true,
        );

        self::assertSame('failed', $result['result']);
        self::assertTrue($result['installed']);
        self::assertFalse($result['enabled']);
        self::assertSame('disabled', $result['state']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_DEPENDENCY_MISSING, $result['error_code']);

        // 启用依赖后，直接重试 enable 无需重新下载安装
        self::assertSame('ok', $executor->enable('sand-dep')['result']);
        self::assertSame('ok', $executor->enable('sand-app')['result']);
        self::assertTrue($registry->isExecutable('sand-app'));

        // 反向依赖拦截：sand-app 已启用时禁止停用 sand-dep
        $blocked = $executor->disable('sand-dep');
        self::assertSame('failed', $blocked['result']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_DEPENDENCY_BLOCKED, $blocked['error_code']);
    }

    public function testLeaseContentionAndRevocationBlockActivation(): void
    {
        $registry = new MemoryPluginRegistry();
        $leasePort = new MemoryLeasePort();
        $leasePort->occupyByOther();
        $executor = $this->makeExecutor($registry, leasePort: $leasePort);

        // L2 租约被其他执行器持有时，install 与 recover 均直接返回 PLUGIN_BUSY，不碰正在运行的任务
        $busyInstall = $executor->install($this->zip('busy', 'sand-busy'), null, allowUnsigned: true);
        self::assertSame('failed', $busyInstall['result']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_BUSY, $busyInstall['error_code']);

        $staged = $this->dir . '/work/staged-active-task';
        mkdir($staged, 0755, true);
        $busyRecover = $executor->recover();
        self::assertSame('failed', $busyRecover['result']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_BUSY, $busyRecover['error_code']);
        self::assertDirectoryExists($staged, '租约忙碌时 recover 不得清理其他执行器的暂存目录');

        // 释放后模拟：在构建候选 assembly 期间租约丢失 -> 绝不得激活新 assembly，也不得写成功态
        $freshLease = new MemoryLeasePort();
        $activatedCount = 0;
        $assembly = new class ($freshLease, $activatedCount) implements AssemblyPort {
            public function __construct(
                private readonly MemoryLeasePort $leasePort,
                public int &$activatedCount,
            ) {
            }

            public function currentReleaseId(): string
            {
                return 'rel-initial';
            }

            public function sealCurrent(string $repoRoot): void
            {
            }

            public function buildCandidate(string $repoRoot): AssemblyReceipt
            {
                // 故障注入：候选装配阶段租约到期丢失
                $this->leasePort->revokeActive();

                return new AssemblyReceipt(true, 'rel-new', 'rel-initial', str_repeat('a', 64));
            }

            public function activate(string $releaseId, ?string $expectedPrevious): AssemblyReceipt
            {
                $this->activatedCount++;

                return new AssemblyReceipt(true, $releaseId, $expectedPrevious, null, true);
            }

            public function rollbackTo(?string $previousReleaseId): AssemblyReceipt
            {
                return new AssemblyReceipt(true, $previousReleaseId, $previousReleaseId, null, true);
            }

            public function verifyCurrent(string $repoRoot): array
            {
                return [];
            }
        };

        $lostExecutor = $this->makeExecutor($registry, leasePort: $freshLease, assemblyPort: $assembly);
        $lost = $lostExecutor->install($this->zip('lost', 'sand-lost'), null, allowUnsigned: true);

        self::assertSame('failed', $lost['result']);
        self::assertSame(ErrorCodeRegistry::LIFECYCLE_LEASE_LOST, $lost['error_code']);
        self::assertSame(0, $activatedCount, '租约丢失后绝不得调用 activate');
        self::assertNull($registry->installedVersion('sand-lost'));
    }

    public function testLockGuardRejectsInvalidLockOrder(): void
    {
        $guard = new LifecycleLockGuard(new MemoryLeasePort());
        $guard->acquireLease();
        $guard->enterMigration();

        try {
            $guard->enterPublish();
            self::fail('持有 L3 迁移锁时不得进入 L4 发布');
        } catch (LifecycleException $error) {
            self::assertSame(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, $error->errorCode);
        } finally {
            $guard->leaveMigration();
            $guard->releaseLease();
        }
    }

    public function testPostgresVsMysqlMigrationFailureBoundaries(): void
    {
        // 1. PostgreSQL 失败边界：事务安全回滚，无未确认残留，自动恢复干净
        $pgRegistry = new MemoryPluginRegistry();
        $pgMigration = $this->makeFakeMigration('pgsql', 'db:pg', failUnconfirmed: false, shouldFail: true);
        $pgExecutor = $this->makeExecutor($pgRegistry, dbDriver: 'pgsql', migrationPort: $pgMigration);

        $pgResult = $pgExecutor->install($this->zip('pgfail', 'sand-pgfail'), null, allowUnsigned: true);
        self::assertSame('failed', $pgResult['result']);
        self::assertSame('migrate', $pgResult['stage']);
        self::assertFalse($pgResult['recovery_required'] ?? false);
        self::assertNotSame(PluginState::Broken, $pgRegistry->pluginRecord('sand-pgfail')?->state);
        self::assertSame([], (new PackageJournal($this->dir . '/work'))->pendingIds());

        // 2. MySQL 8.4 DDL 隐式提交失败边界：存在未确认残留，必须置 broken + 保留 journal，recover 绝不报成功
        $mysqlRegistry = new MemoryPluginRegistry();
        $mysqlMigration = $this->makeFakeMigration('mysql', 'db:mysql84', failUnconfirmed: true, shouldFail: true);
        $mysqlExecutor = $this->makeExecutor($mysqlRegistry, dbDriver: 'mysql', migrationPort: $mysqlMigration);

        $mysqlResult = $mysqlExecutor->install($this->zip('myfail', 'sand-myfail'), null, allowUnsigned: true);
        self::assertSame('failed', $mysqlResult['result']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $mysqlResult['error_code']);
        self::assertTrue($mysqlResult['recovery_required'] ?? false);
        self::assertSame(PluginState::Broken, $mysqlRegistry->pluginRecord('sand-myfail')?->state);
        self::assertNotEmpty((new PackageJournal($this->dir . '/work'))->pendingIds(), '未确认残留必须保留 journal');

        // 再次调用 recover：存在未确认残留时绝不得报告为成功
        $recoverResult = $mysqlExecutor->recover();
        self::assertSame('failed', $recoverResult['result']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $recoverResult['error_code']);
        self::assertTrue($recoverResult['recovery_required'] ?? false);
    }

    /** @return iterable<string, array{string, bool, bool, list<string>, bool}> */
    public static function receiptWriteFailures(): iterable
    {
        yield 'PostgreSQL 迁移已提交' => ['pgsql', true, false, ['0002'], true];
        yield 'MySQL 部分提交' => ['mysql', false, true, ['0002'], true];
        yield 'MySQL 提交结果不明' => ['mysql', false, true, [], false];
    }

    /** @param list<string> $appliedVersions */
    #[DataProvider('receiptWriteFailures')]
    public function testMigrationReceiptWriteFailureNeverRestoresOldRunnableState(
        string $driver,
        bool $succeeded,
        bool $unconfirmed,
        array $appliedVersions,
        bool $expectCommitted,
    ): void {
        $app = 'sand-receiptfail';
        $registry = new MemoryPluginRegistry();
        $first = $this->makeExecutor($registry, dbDriver: $driver, migrationPort: $this->makeFakeMigration($driver, 'db:' . $driver));
        self::assertSame('ok', $first->install($this->zip('receipt-base', $app), null, allowUnsigned: true)['result']);
        self::assertSame('ok', $first->enable($app)['result']);

        $executor = $this->makeExecutor(
            $registry,
            dbDriver: $driver,
            migrationPort: $this->makeFaultyReceiptMigration($driver, $succeeded, $unconfirmed, $appliedVersions),
        );

        $result = $executor->upgrade($this->zip('receipt-up', $app, ['version' => '0.2.0']), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $result['error_code']);
        self::assertTrue($result['recovery_required'] ?? false);
        self::assertSame($expectCommitted, $result['migration_committed'] ?? false);
        self::assertFalse($result['rolled_back'] ?? true, '回执写失败后不得声称整体回滚');
        self::assertSame(PluginState::Broken, $registry->pluginRecord($app)?->state);
        self::assertFalse($registry->isExecutable($app));
        self::assertSame('failed', $executor->enable($app)['result'], '结果不明时旧版不得重新启用执行');

        $journal = new PackageJournal($this->dir . '/work');
        $pending = $journal->pendingIds();
        self::assertCount(1, $pending, '回执写失败必须保留 journal 证据');
        $entry = $journal->readEntry($pending[0]);
        self::assertNotNull($entry);
        self::assertSame([], $entry['migration_receipts'], '注入点要求迁移回执确实未写入');
        self::assertNotSame([], $entry['unconfirmed_residue']);
        self::assertIsString($entry['backup']);
        self::assertDirectoryExists($entry['backup'], '旧版备份必须保留作人工核对证据');
        $manifest = (string) file_get_contents($this->repoDir . '/server/plugin/' . $app . '/manifest.json');
        self::assertStringContainsString('0.2.0', $manifest, '不得把新库结构现场回滚成旧版文件');
        $recovered = $executor->recover();
        self::assertSame('failed', $recovered['result']);
        self::assertTrue($recovered['recovery_required'] ?? false);
        self::assertSame([$pending[0]], $journal->pendingIds());
    }

    public function testPartiallyCommittedPostgresUpgradeIsNeverRestoredToTheOldRunnableState(): void
    {
        $registry = new MemoryPluginRegistry();
        $first = $this->makeExecutor($registry, migrationPort: $this->makeFakeMigration('pgsql', 'db:pg'));
        self::assertSame('ok', $first->install($this->zip('partial', 'sand-partial'), null, allowUnsigned: true)['result']);
        self::assertSame('ok', $first->enable('sand-partial')['result']);

        $partial = new class implements MigrationPort {
            public function acquireLock(string $connectionName): void
            {
            }

            public function releaseLock(string $connectionName): void
            {
            }

            public function migrate(string $app, string $namespace, string $pluginPath, string $driver, array $context = []): MigrationReceipt
            {
                return new MigrationReceipt(
                    namespace: $namespace,
                    batchId: '',
                    driver: $driver,
                    succeeded: false,
                    appliedVersions: ['0002'],
                    unconfirmedResidue: true,
                    errorCode: ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED,
                    detail: 'second migration failed',
                );
            }

            public function verifyOwnership(string $app, string $databaseIdentity, array $entries): array
            {
                return ['verified' => true, 'unconfirmed' => false, 'missing' => [], 'problems' => []];
            }

            public function dropOwnedObject(OwnershipRecord $entry): bool
            {
                return true;
            }
        };
        $executor = $this->makeExecutor($registry, migrationPort: $partial);

        $result = $executor->upgrade($this->zip('partial-up', 'sand-partial', ['version' => '0.2.0']), null, allowUnsigned: true);

        self::assertTrue($result['recovery_required'] ?? false);
        self::assertTrue($result['migration_committed'] ?? false);
        self::assertFalse($result['rolled_back'] ?? true);
        self::assertSame(PluginState::Broken, $registry->pluginRecord('sand-partial')?->state);
        self::assertFalse($registry->isExecutable('sand-partial'));
        self::assertSame('failed', $executor->enable('sand-partial')['result']);
        $journal = new PackageJournal($this->dir . '/work');
        $pending = $journal->pendingIds();
        self::assertCount(1, $pending);
        $entry = $journal->readEntry($pending[0]);
        self::assertNotNull($entry);
        self::assertIsString($entry['backup']);
        self::assertDirectoryExists($entry['backup'], '旧版文件只作恢复证据保留，不得放回运行目录');
        $manifest = (string) file_get_contents($this->repoDir . '/server/plugin/sand-partial/manifest.json');
        self::assertStringContainsString('0.2.0', $manifest);
        self::assertSame('failed', $executor->recover()['result']);
        self::assertSame([$pending[0]], $journal->pendingIds());
    }

    public function testExecutorOvertakenMidTaskLeavesOnlyTheRecoveryMarker(): void
    {
        $registry = new MemoryPluginRegistry();
        $leasePort = new MemoryLeasePort();
        $queue = new MemoryLifecycleQueue();
        $migration = new class ($leasePort) implements MigrationPort {
            public function __construct(private readonly MemoryLeasePort $leasePort)
            {
            }

            public function acquireLock(string $connectionName): void
            {
            }

            public function releaseLock(string $connectionName): void
            {
            }

            public function migrate(string $app, string $namespace, string $pluginPath, string $driver, array $context = []): MigrationReceipt
            {
                $this->leasePort->occupyByOther();

                return new MigrationReceipt($namespace, '', $driver, true);
            }

            public function verifyOwnership(string $app, string $databaseIdentity, array $entries): array
            {
                return ['verified' => true, 'unconfirmed' => false, 'missing' => [], 'problems' => []];
            }

            public function dropOwnedObject(OwnershipRecord $entry): bool
            {
                return true;
            }
        };
        $zip = $this->zip('taken', 'sand-taken');
        $task = $queue->enqueue('plugin_install', 'sand-taken', 'cli', 'req-taken', hash('sha256', 'taken'), 'cli', 'ops@host', [
            'zip' => $zip,
            'allow_unsigned' => true,
            'package_sha256' => hash_file('sha256', $zip),
        ]);
        $assembly = new ContractAssemblyPort();

        $this->makeExecutor($registry, queue: $queue, leasePort: $leasePort, migrationPort: $migration, assemblyPort: $assembly)
            ->claimAndExecute($task->publicId);

        $after = $queue->find($task->publicId);
        self::assertSame(LifecycleTask::STATE_RECOVERING, $after?->state);
        self::assertTrue($after->recoveryRequired);
        self::assertNull($assembly->currentReleaseId(), '失租后不得发布');
        self::assertNull($registry->installedVersion('sand-taken'));
    }

    public function testCompatGateBlocksReservedNamespaceAndMissingExtension(): void
    {
        $registry = new MemoryPluginRegistry();
        $executor = $this->makeExecutor($registry, databaseFacts: PluginDatabaseFacts::of('pgsql', '16.4', ['pg_trgm']));

        // 保留字拦截
        $reserved = $executor->install($this->zip('sys', 'sand-system'), null, allowUnsigned: true);
        self::assertSame('failed', $reserved['result']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_NAMESPACE_RESERVED, $reserved['error_code']);

        // PG 必需扩展缺失拦截
        $extZip = $this->zip('vec', 'sand-vec', [
            'database_requirements' => [
                'pgsql' => [
                    'min_version' => '15.0',
                    'extensions' => ['required' => ['vector']],
                ],
            ],
        ]);
        $extResult = $executor->install($extZip, null, allowUnsigned: true);
        self::assertSame('failed', $extResult['result']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_DB_EXT_MISSING, $extResult['error_code']);
    }

    public function testQueueIdempotencySingleFlightAndClaimExecution(): void
    {
        $conn = $this->openExtendedSqliteDb();
        try {
            $dbLease = new MemoryLeasePort();
            $registry = new DbalPluginRegistry($conn, $dbLease);
            $queue = new DbalLifecycleQueue($conn);
            $zip = $this->zip('queued', 'sand-queued');

            // L0 幂等：同键同体返回原申请
            $taskFirst = $queue->enqueue('plugin_install', 'sand-queued', 'cli', 'req-1', hash('sha256', 'body-a'), 'cli', 'ops@host');
            $taskSecond = $queue->enqueue('plugin_install', 'sand-queued', 'cli', 'req-1', hash('sha256', 'body-a'), 'cli', 'ops@host');
            self::assertSame($taskFirst->publicId, $taskSecond->publicId);

            // L0 冲突：同键异体抛 IDEMPOTENCY_KEY_REUSED
            try {
                $queue->enqueue('plugin_install', 'sand-queued', 'cli', 'req-1', hash('sha256', 'body-b'), 'cli', 'ops@host');
                self::fail('同键异体必须抛 IDEMPOTENCY_KEY_REUSED');
            } catch (LifecycleException $error) {
                self::assertSame(ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED, $error->errorCode);
            }

            // L1 单飞：已有 queued 申请时拒绝第二个申请
            try {
                $queue->enqueue('plugin_install', 'sand-other', 'cli', 'req-2', hash('sha256', 'body-c'), 'cli', 'ops@host');
                self::fail('单飞冲突必须抛 PLUGIN_BUSY');
            } catch (LifecycleException $error) {
                self::assertSame(ErrorCodeRegistry::PLUGIN_BUSY, $error->errorCode);
            }

            // 内存队列带 payload 走完整认领执行
            $memQueue = new MemoryLifecycleQueue();
            $queued = $memQueue->enqueue('plugin_install', 'sand-queued', 'web', 'req-web-1', hash('sha256', 'install'), 'cli', 'admin#1', [
                'zip' => $zip,
                'allow_unsigned' => true,
                'package_sha256' => hash_file('sha256', $zip),
            ]);
            $executor = $this->makeExecutor($registry, queue: $memQueue, leasePort: $dbLease);
            $outcome = $executor->claimAndExecute($queued->publicId);

            self::assertTrue($outcome['claimed']);
            $finishedTask = $outcome['task'];
            self::assertNotNull($finishedTask);
            self::assertSame(LifecycleTask::STATE_SUCCEEDED, $finishedTask->state);
            self::assertSame(1, $finishedTask->attemptNo);
            self::assertSame(PluginState::Disabled, $registry->pluginRecord('sand-queued')?->state);
            self::assertFalse($registry->isExecutable('sand-queued'));
        } finally {
            $conn->close();
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string}> 对已签名申请的改动与应得错误码 */
    public static function alteredRequests(): iterable
    {
        yield '没有登记包摘要' => [['package_sha256' => null], ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID];
        yield '包摘要不符' => [['package_sha256' => str_repeat('0', 64)], ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID];
        yield '没有登记签名身份' => [['signature_key_id' => null], ErrorCodeRegistry::PLUGIN_SIGNATURE_INVALID];
        yield '签名身份不符' => [['signature_key_id' => 'other-key-v1'], ErrorCodeRegistry::PLUGIN_SIGNATURE_INVALID];
        yield '签名被拿掉' => [['signature' => null, 'allow_unsigned' => true], ErrorCodeRegistry::PLUGIN_SIGNATURE_INVALID];
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('alteredRequests')]
    public function testClaimRejectsAlteredPackageIdentity(array $changes, string $code): void
    {
        $outcome = $this->claimSigned($changes);

        self::assertSame('claim', $outcome['result']['stage'] ?? null);
        self::assertSame($code, $outcome['result']['error_code'] ?? null);
        self::assertDirectoryDoesNotExist($this->repoDir . '/server/plugin/sand-signed');
    }

    public function testClaimAcceptsRegisteredPackageIdentity(): void
    {
        $outcome = $this->claimSigned([]);

        self::assertSame('ok', $outcome['result']['result'] ?? null);
        self::assertTrue($outcome['result']['signature_verified'] ?? null);
    }

    /**
     * @param array<string, mixed> $changes
     * @return array{claimed: bool, task: ?LifecycleTask, result: ?array<string, mixed>}
     */
    private function claimSigned(array $changes): array
    {
        $zip = $this->zip('signed', 'sand-signed');
        $signature = $this->dir . '/signed.sig';
        PackageSigningKit::writeSidecar($signature, PackageSigningKit::TEST_KID, PackageSigningKit::signWithTestKey((string) file_get_contents($zip)));
        $queue = new MemoryLifecycleQueue();
        $task = $queue->enqueue('plugin_install', 'sand-signed', 'cli', 'req-signed', hash('sha256', 'signed'), 'cli', 'ops@host', $changes + [
            'zip' => $zip,
            'signature' => $signature,
            'allow_unsigned' => false,
            'package_sha256' => hash_file('sha256', $zip),
            'signature_key_id' => PackageSigningKit::TEST_KID,
        ]);

        return $this->makeExecutor(new MemoryPluginRegistry(), queue: $queue)->claimAndExecute($task->publicId);
    }

    /** @return iterable<string, array{bool}> */
    public static function committedTerminals(): iterable
    {
        yield '提交标记已落盘' => [true];
        yield '终态已写账本、提交标记未落盘' => [false];
    }

    #[DataProvider('committedTerminals')]
    public function testRecoverCommittedTerminalOnlyCleansEvidenceAndNeverDeletesPlugin(bool $marked): void
    {
        $registry = new MemoryPluginRegistry($this->dir . '/registry.state');
        $work = $this->dir . '/work';
        $plugin = $this->repoDir . '/server/plugin/sand-committed';
        $backup = $work . '/backup-sand-committed-upgrade-000000000000';
        mkdir($plugin, 0755, true);
        mkdir($backup, 0755, true);
        file_put_contents($plugin . '/manifest.json', '{"app":"sand-committed"}');
        $sha = hash_file('sha256', $plugin . '/manifest.json');
        self::assertIsString($sha);
        $registry->recordInstall('sand-committed', 'sand-committed', '0.9.0', 'old');
        $snapshot = $registry->snapshot('sand-committed');

        $journal = new PackageJournal($work);
        $id = $journal->begin('upgrade', 'sand-committed', 'keep', $plugin, $snapshot);
        $journal->bindRequest($id, null, 1);
        $journal->setPaths($id, backup: $backup);
        $journal->mark($id, 'backup');
        $journal->recordFileStep($id, 'place', $plugin, 'committed', $sha);
        $journal->mark($id, 'placed');
        $journal->recordAssembly($id, new AssemblyReceipt(true, 'rel-new', null, null, true));
        $registry->transitionState('sand-committed', PluginState::Upgrading);
        $registry->transitionState('sand-committed', PluginState::Disabled, [
            'version' => '1.0.0', 'manifest_sha256' => $sha, 'active_release_id' => 'rel-new',
        ]);
        if ($marked) {
            $journal->mark($id, 'committed');
        }

        $result = $this->makeExecutor($registry)->recover();

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertDirectoryExists($plugin, '终态已提交时恢复绝不按 placed 反删当前插件目录');
        self::assertDirectoryDoesNotExist($backup);
        self::assertSame('1.0.0', $registry->installedVersion('sand-committed'));
        self::assertSame([], $journal->pendingIds(), '无残留的终态 journal 收尾后应删除');
    }

    public function testRecoverMigrationCommittedWithoutTerminalRequiresRecovery(): void
    {
        $registry = new MemoryPluginRegistry();
        $work = $this->dir . '/work';
        $plugin = $this->repoDir . '/server/plugin/sand-migcommitted';
        mkdir($plugin, 0755, true);
        $journal = new PackageJournal($work);
        $id = $journal->begin('install', 'sand-migcommitted', 'keep', $plugin);
        $journal->mark($id, 'placed');
        $journal->recordMigration($id, new MigrationReceipt(
            namespace: 'sand_migcommitted',
            batchId: 'batch-committed',
            driver: 'mysql',
            succeeded: true,
            appliedVersions: ['0001'],
        ));

        $result = $this->makeExecutor($registry, dbDriver: 'mysql')->recover();

        self::assertSame('failed', $result['result']);
        self::assertTrue($result['recovery_required'] ?? false);
        self::assertContains($id, $journal->pendingIds(), '迁移已提交而终态未提交时必须保留证据');
        self::assertDirectoryExists($plugin, '无法证明安全回滚时不得删除现场');
    }

    public function testMigrationCommittedThenPublishFailurePreservesEvidence(): void
    {
        $assembly = new class implements AssemblyPort {
            public function currentReleaseId(): ?string
            {
                return null;
            }

            public function sealCurrent(string $repoRoot): void
            {
            }

            public function buildCandidate(string $repoRoot): AssemblyReceipt
            {
                return new AssemblyReceipt(true, 'rel-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', null, str_repeat('a', 64));
            }

            public function activate(string $releaseId, ?string $expectedPrevious): AssemblyReceipt
            {
                return new AssemblyReceipt(false, null, $expectedPrevious, null, false, ['publish injected failure'], ErrorCodeRegistry::ASSEMBLY_MISMATCH);
            }

            public function rollbackTo(?string $previousReleaseId): AssemblyReceipt
            {
                return new AssemblyReceipt(true, $previousReleaseId, null, null, true);
            }

            public function verifyCurrent(string $repoRoot): array
            {
                return [];
            }
        };
        $registry = new MemoryPluginRegistry();
        $executor = $this->makeExecutor(
            $registry,
            migrationPort: $this->makeFakeMigration('mysql', 'db:mysql84'),
            assemblyPort: $assembly,
        );

        $result = $executor->install($this->zip('pubfail', 'sand-pubfail'), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('collect', $result['stage']);
        self::assertTrue($result['migration_committed'] ?? false);
        self::assertFalse($result['rolled_back'] ?? true, '迁移已提交后绝不得声称整体回滚');
        self::assertTrue($result['recovery_required'] ?? false);
        self::assertSame(PluginState::Broken, $registry->pluginRecord('sand-pubfail')?->state);
        self::assertNotEmpty((new PackageJournal($this->dir . '/work'))->pendingIds(), '迁移后发布失败必须保留 journal 证据');
    }

    public function testLateUninstallDoesNotTouchReinstalledGeneration(): void
    {
        $registry = new MemoryPluginRegistry();
        $queue = new MemoryLifecycleQueue();
        $executor = $this->makeExecutor($registry, queue: $queue);
        self::assertSame('ok', $executor->install($this->zip('hello', 'sand-hello'), null, allowUnsigned: true)['result']);
        $version = $registry->pluginRecord('sand-hello')?->stateVersion;
        self::assertIsInt($version);
        $queue->enqueue(
            'plugin_uninstall', 'sand-hello', 'official', 'late', hash('sha256', 'late'), 'cli', 'cli:test',
            binding: new LifecycleRequestBinding(expectedStateVersion: $version),
        );
        self::assertSame('ok', $executor->enable('sand-hello')['result']);

        $claimed = $executor->claimAndExecute();

        self::assertSame(ErrorCodeRegistry::STALE_VERSION, $claimed['task']?->errorCode);
        self::assertTrue($registry->isExecutable('sand-hello'));
        self::assertDirectoryExists($this->repoDir . '/server/plugin/sand-hello');
    }

    public function testClaimSettlesStaleRunningBeforeTakingNextQueued(): void
    {
        $conn = $this->openExtendedSqliteDb();
        try {
            foreach ([
                [
                    'public_id' => '11111111-1111-4111-8111-111111111111',
                    'kind' => 'plugin_install', 'target_code' => 'sand-stale', 'source' => 'official',
                    'purge_data' => 0, 'state' => 'running', 'progress' => 20, 'rolled_back' => 0,
                    'request_id' => 'stale-running', 'request_hash' => hash('sha256', 'stale-running'),
                    'actor_type' => 'cli', 'actor_ref' => 'cli:test', 'fence_token' => 1,
                    'attempt_no' => 1, 'recovery_required' => 0, 'requested_by' => null,
                ],
                [
                    'public_id' => '22222222-2222-4222-8222-222222222222',
                    'kind' => 'plugin_enable', 'target_code' => 'sand-next', 'source' => 'official',
                    'purge_data' => 0, 'state' => 'queued', 'progress' => 0, 'rolled_back' => 0,
                    'request_id' => 'next-queued', 'request_hash' => hash('sha256', 'next-queued'),
                    'actor_type' => 'cli', 'actor_ref' => 'cli:test', 'attempt_no' => 0,
                    'recovery_required' => 0, 'requested_by' => null,
                ],
            ] as $row) {
                $conn->insert('sand_system_lifecycle_request', $row);
            }

            $claimed = (new DbalLifecycleQueue($conn))->claim('executor-new', 9);

            self::assertNotNull($claimed);
            self::assertSame('sand-next', $claimed->targetCode);
            $stale = $conn->fetchAssociative('SELECT state, recovery_required, error_code FROM sand_system_lifecycle_request WHERE request_id = ?', ['stale-running']);
            self::assertIsArray($stale);
            self::assertSame('recovering', $stale['state']);
            self::assertTrue($stale['recovery_required'] === 1 || $stale['recovery_required'] === '1');
            self::assertSame(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $stale['error_code']);
        } finally {
            $conn->close();
        }
    }

    public function testPurgeOfflineIsRefusedUpFront(): void
    {
        $registry = new MemoryPluginRegistry();
        $executor = $this->makeExecutor($registry, migrationPort: $this->makeFakeMigration('pgsql', 'db:pg-main'));
        self::assertSame('ok', $executor->install($this->zip('purge', 'sand-purge'), null, allowUnsigned: true)['result']);
        self::assertSame('ok', $executor->uninstall('sand-purge', 'keep')['result']);
        $owned = $registry->ownedObjects('sand-purge');
        self::assertCount(1, $owned);

        $refused = $executor->purgeOffline('sand-purge');

        self::assertSame(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, $refused['error_code']);
        self::assertSame([], $refused['purged_objects']);
        self::assertEquals($owned, $registry->ownedObjects('sand-purge'));
        self::assertSame(PluginState::Uninstalled, $registry->pluginRecord('sand-purge')?->state);
        self::assertSame([], (new PackageJournal($this->dir . '/work'))->pendingIds());
    }

    public function testRecoverKeepsInterruptedPurgeEvidence(): void
    {
        $journal = new PackageJournal($this->dir . '/work');
        $id = $journal->begin('purge_offline', 'sand-purge', 'purge', $this->repoDir . '/server/plugin/sand-purge');
        $journal->mark($id, 'dropped:sand_purge_items');

        $result = $this->makeExecutor(new MemoryPluginRegistry())->recover();

        self::assertSame('failed', $result['result']);
        self::assertTrue($journal->isPending($id));
    }

    /** @return iterable<string, array{?string, string, string}> 日志状态、中断时的阶段、应得终态 */
    public static function interruptedRequests(): iterable
    {
        yield '日志未提交则回滚' => ['rollback', 'running', LifecycleTask::STATE_FAILED];
        yield '日志已提交则成功' => ['committed', 'running', LifecycleTask::STATE_SUCCEEDED];
        yield '提交后日志已删' => [null, 'committed', LifecycleTask::STATE_SUCCEEDED];
        yield '尚未留下日志' => [null, 'running', LifecycleTask::STATE_FAILED];
    }

    #[DataProvider('interruptedRequests')]
    public function testRecoverClosesTheInterruptedRequest(?string $journaled, string $stage, string $state): void
    {
        $queue = new MemoryLifecycleQueue();
        $executor = $this->makeExecutor(new MemoryPluginRegistry($this->dir . '/registry.state'), queue: $queue);
        $work = $this->dir . '/work';
        self::assertTrue(is_dir($work) || mkdir($work, 0755, true));
        $queue->enqueue('plugin_install', 'sand-lost', 'official', 'lost', hash('sha256', 'lost'), 'cli', 'cli:test');
        $task = $queue->claim('executor-dead', 0);
        self::assertNotNull($task);
        $queue->updateProgress($task->publicId, 0, [
            'stage' => $stage,
            'recovery_ref' => 'work:' . hash('sha256', (string) realpath($work)),
        ]);
        if ($journaled !== null) {
            $plugin = $this->repoDir . '/server/plugin/sand-lost';
            $journal = new PackageJournal($work);
            $id = $journal->begin('install', 'sand-lost', 'keep', $plugin);
            $journal->bindRequest($id, $task->publicId, 0);
            if ($journaled === 'committed') {
                mkdir($plugin, 0755, true);
                $journal->mark($id, 'committed');
            }
        }

        self::assertSame('ok', $executor->recover()['result']);

        $closed = $queue->find($task->publicId);
        self::assertSame($state, $closed?->state);
        self::assertFalse($closed->recoveryRequired);
        self::assertSame($state === LifecycleTask::STATE_FAILED, $closed->rolledBack);
        self::assertSame([], $queue->listActive());
    }

    public function testRecoverLeavesRequestFromOtherWorkDirectoryUnresolved(): void
    {
        $queue = new MemoryLifecycleQueue();
        $executor = $this->makeExecutor(new MemoryPluginRegistry(), queue: $queue);
        $queue->enqueue('plugin_install', 'sand-lost', 'official', 'lost', hash('sha256', 'lost'), 'cli', 'cli:test');
        $task = $queue->claim('executor-dead', 0);
        self::assertNotNull($task);
        $queue->updateProgress($task->publicId, 0, ['stage' => 'running', 'recovery_ref' => 'work:elsewhere']);

        $executor->recover();

        self::assertSame(LifecycleTask::STATE_RECOVERING, $queue->find($task->publicId)?->state);
    }

    public function testCliStatusMatchesRegistryAcrossLifecycle(): void
    {
        $script = PackageKit::repoRoot() . '/tools/package-ops';
        $zip = $this->zip('cli-flow', 'sand-cli');
        $base = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script);
        $opts = ' --registry memory --db pgsql --repo-root ' . escapeshellarg($this->repoDir)
            . ' --plugin-dir ' . escapeshellarg($this->repoDir . '/server/plugin')
            . ' --work-dir ' . escapeshellarg($this->dir . '/work')
            . ' --trust-dir ' . escapeshellarg($this->dir . '/trust');

        // 1. CLI install -> status 必须显示 disabled 且 executable=false
        $cliOut = [];
        $cliCode = 0;
        exec($base . ' install ' . escapeshellarg($zip) . $opts . ' --allow-unsigned 2>&1', $cliOut, $cliCode);
        self::assertSame(0, $cliCode, implode("\n", $cliOut));

        $cliOut = [];
        exec($base . ' status sand-cli --json' . $opts . ' 2>&1', $cliOut, $cliCode);
        self::assertSame(0, $cliCode, implode("\n", $cliOut));
        $statusInstalled = json_decode(implode("\n", $cliOut), true);
        self::assertIsArray($statusInstalled);
        self::assertIsArray($statusInstalled[0] ?? null);
        self::assertSame('disabled', $statusInstalled[0]['state'] ?? null);
        self::assertFalse($statusInstalled[0]['is_executable'] ?? true);

        // 2. CLI enable -> status 显示 enabled 且 executable=true
        $cliOut = [];
        exec($base . ' enable sand-cli' . $opts . ' 2>&1', $cliOut, $cliCode);
        self::assertSame(0, $cliCode, implode("\n", $cliOut));

        $cliOut = [];
        exec($base . ' status sand-cli --json' . $opts . ' 2>&1', $cliOut, $cliCode);
        $statusEnabled = json_decode(implode("\n", $cliOut), true);
        self::assertIsArray($statusEnabled);
        self::assertIsArray($statusEnabled[0] ?? null);
        self::assertSame('enabled', $statusEnabled[0]['state'] ?? null);
        self::assertTrue($statusEnabled[0]['is_executable'] ?? false);

        // 3. CLI disable -> status 显示 disabled 且 executable=false
        $cliOut = [];
        exec($base . ' disable sand-cli' . $opts . ' 2>&1', $cliOut, $cliCode);
        self::assertSame(0, $cliCode, implode("\n", $cliOut));

        // 4. CLI uninstall --data delete 被 D03 拒绝
        $cliOut = [];
        exec($base . ' uninstall sand-cli --data delete' . $opts . ' 2>&1', $cliOut, $cliCode);
        self::assertSame(1, $cliCode);
        self::assertStringContainsString(ErrorCodeRegistry::PLUGIN_PURGE_FORBIDDEN, implode("\n", $cliOut));

        // 5. CLI uninstall --data keep -> status 显示 uninstalled
        $cliOut = [];
        exec($base . ' uninstall sand-cli --data keep' . $opts . ' 2>&1', $cliOut, $cliCode);
        self::assertSame(0, $cliCode, implode("\n", $cliOut));

        $cliOut = [];
        exec($base . ' status sand-cli --json' . $opts . ' 2>&1', $cliOut, $cliCode);
        $statusRemoved = json_decode(implode("\n", $cliOut), true);
        self::assertIsArray($statusRemoved);
        self::assertIsArray($statusRemoved[0] ?? null);
        self::assertSame('uninstalled', $statusRemoved[0]['state'] ?? null);
    }

    private function makeExecutor(
        LifecycleRegistry $registry,
        string $dbDriver = 'pgsql',
        ?LifecycleQueue $queue = null,
        ?MemoryLeasePort $leasePort = null,
        ?MigrationPort $migrationPort = null,
        ?AssemblyPort $assemblyPort = null,
        ?PluginDatabaseFacts $databaseFacts = null,
    ): PackageExecutor {
        return new PackageExecutor(
            registry: $registry,
            repoRoot: $this->repoDir,
            pluginDir: $this->repoDir . '/server/plugin',
            workDir: $this->dir . '/work',
            databaseFacts: $databaseFacts ?? PluginDatabaseFacts::of($dbDriver, $dbDriver === 'mysql' ? '8.4.3' : '15.8'),
            buildManifest: $this->manifestPath(),
            queue: $queue,
            leasePort: $leasePort ?? new MemoryLeasePort(),
            migrationPort: $migrationPort ?? new NoopMigrationPort(),
            assemblyPort: $assemblyPort ?? new ContractAssemblyPort(),
        );
    }

    /** @param list<string> $appliedVersions */
    private function makeFaultyReceiptMigration(
        string $driver,
        bool $succeeded,
        bool $unconfirmed,
        array $appliedVersions,
    ): MigrationPort {
        return new class ($driver, $succeeded, $unconfirmed, $appliedVersions) implements MigrationPort {
            /** @param list<string> $appliedVersions */
            public function __construct(
                private readonly string $driver,
                private readonly bool $succeeded,
                private readonly bool $unconfirmed,
                private readonly array $appliedVersions,
            ) {
            }

            public function acquireLock(string $connectionName): void
            {
            }

            public function releaseLock(string $connectionName): void
            {
            }

            public function migrate(string $app, string $namespace, string $pluginPath, string $driver, array $context = []): MigrationReceipt
            {
                return new MigrationReceipt(
                    namespace: $namespace,
                    batchId: 'batch-receipt-write-failure',
                    driver: $this->driver,
                    succeeded: $this->succeeded,
                    appliedVersions: $this->appliedVersions,
                    rolledBack: !$this->unconfirmed,
                    unconfirmedResidue: $this->unconfirmed,
                    errorCode: $this->succeeded ? null : ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED,
                    // 非法 UTF-8 让 journal JSON 编码在写回执时确定性失败；后续重写 journal 不受影响
                    detail: "receipt-write-failure-\xB1\x31",
                );
            }

            public function verifyOwnership(string $app, string $databaseIdentity, array $entries): array
            {
                return ['verified' => true, 'unconfirmed' => false, 'missing' => [], 'problems' => []];
            }

            public function dropOwnedObject(OwnershipRecord $entry): bool
            {
                return true;
            }
        };
    }

    private function makeFakeMigration(
        string $driver,
        string $dbIdentity,
        bool $shouldFail = false,
        bool $failUnconfirmed = false,
    ): MigrationPort {
        return new class ($driver, $dbIdentity, $shouldFail, $failUnconfirmed) implements MigrationPort {
            public function __construct(
                private readonly string $driver,
                private readonly string $dbIdentity,
                private readonly bool $shouldFail,
                private readonly bool $failUnconfirmed,
            ) {
            }

            public function acquireLock(string $connectionName): void
            {
            }

            public function releaseLock(string $connectionName): void
            {
            }

            public function migrate(string $app, string $namespace, string $pluginPath, string $driver, array $context = []): MigrationReceipt
            {
                if ($this->shouldFail) {
                    return new MigrationReceipt(
                        namespace: $namespace,
                        batchId: 'batch-fail-' . $this->driver,
                        driver: $this->driver,
                        succeeded: false,
                        rolledBack: !$this->failUnconfirmed,
                        unconfirmedResidue: $this->failUnconfirmed,
                        errorCode: $this->failUnconfirmed ? ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED : ErrorCodeRegistry::INTERNAL_ERROR,
                        detail: $this->failUnconfirmed ? 'mysql ddl implicit commit interrupted' : 'pgsql tx rolled back',
                    );
                }
                $prefix = PluginNamingGuard::expectedTablePrefix($app);
                $entry = new OwnershipRecord(
                    pluginCode: $app,
                    connectionName: 'default',
                    databaseIdentity: $this->dbIdentity,
                    schemaName: 'public',
                    objectType: 'table',
                    objectName: $prefix . 'items',
                    migrationNamespace: $namespace,
                    migrationVersion: '0001',
                    definitionHash: hash('sha256', $prefix . 'items'),
                );

                return new MigrationReceipt(
                    namespace: $namespace,
                    batchId: 'batch-ok-' . $app,
                    driver: $this->driver,
                    succeeded: true,
                    appliedVersions: ['0001'],
                    ownedObjects: [$entry],
                );
            }

            public function verifyOwnership(string $app, string $databaseIdentity, array $entries): array
            {
                return ['verified' => true, 'unconfirmed' => false, 'missing' => [], 'problems' => []];
            }

            public function dropOwnedObject(OwnershipRecord $entry): bool
            {
                return true;
            }
        };
    }

    private function openExtendedSqliteDb(): Connection
    {
        $conn = PluginLedgerSchema::open();
        $conn->executeStatement(
            'CREATE TABLE sand_system_lifecycle_request ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' public_id VARCHAR(36) NOT NULL UNIQUE,'
            . ' kind VARCHAR(32) NOT NULL,'
            . ' target_code VARCHAR(64) NOT NULL,'
            . ' from_version VARCHAR(32),'
            . ' to_version VARCHAR(32),'
            . ' source VARCHAR(16) NOT NULL,'
            . ' items TEXT,'
            . ' package_file_id INTEGER,'
            . ' package_sha256 VARCHAR(64),'
            . ' signature_key_id VARCHAR(64),'
            . ' payload TEXT,'
            . ' purge_data INTEGER NOT NULL DEFAULT 0,'
            . ' state VARCHAR(16) NOT NULL,'
            . ' stage VARCHAR(64),'
            . ' stage_key VARCHAR(64),'
            . ' progress INTEGER NOT NULL DEFAULT 0,'
            . ' rolled_back INTEGER NOT NULL DEFAULT 0,'
            . ' error_code VARCHAR(64),'
            . ' error_message TEXT,'
            . ' request_id VARCHAR(64) NOT NULL UNIQUE,'
            . ' request_hash VARCHAR(64),'
            . ' actor_type VARCHAR(16),'
            . ' actor_ref VARCHAR(128),'
            . ' executor_id VARCHAR(128),'
            . ' fence_token INTEGER,'
            . ' attempt_no INTEGER NOT NULL DEFAULT 0,'
            . ' release_id VARCHAR(64),'
            . ' previous_release_id VARCHAR(64),'
            . ' migration_batch_id VARCHAR(64),'
            . ' recovery_ref VARCHAR(255),'
            . ' recovery_required INTEGER NOT NULL DEFAULT 0,'
            . ' requested_by INTEGER,'
            . ' start_time DATETIME,'
            . ' heartbeat_time DATETIME,'
            . ' finish_time DATETIME)',
        );

        return $conn;
    }

    private function manifestPath(): string
    {
        return $this->repoDir . '/server/build-manifest.json';
    }

    /** @param array<string, mixed>|null $overrides */
    private function zip(string $name, string $app, ?array $overrides = null): string
    {
        $file = $this->dir . '/' . $name . '.zip';
        if ($app === 'sand-hello') {
            PackageKit::fixtureZip($file, 'sand-hello', PackageKit::fixtureManifest('sand-hello', $overrides));
        } else {
            PackageKit::releaseZip($file, $app, $overrides ?? []);
        }

        return $file;
    }
}
