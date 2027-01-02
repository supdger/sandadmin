<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Infra\BuildKind;
use Sandadmin\Infra\File\SafeFs;

/**
 * 插件生命周期唯一执行器与恢复系统（N07 核心）：
 * - 网页与 CLI 的安装、升级、启停、卸载、恢复和离线受控清理共用申请队列，由本执行器串行认领；
 * - 严格按冻结加锁顺序（L2 生命周期租约 -> L3 目标库迁移锁 -> 释放 L3 -> L4 装配发布切换 -> 复核 L2 -> 释放 L2）执行；
 * - 安装与升级只操作隔离副本，按摘要、验签、标准发行包检查、兼容判定的顺序准入，1.0 在改动前拒绝带迁移的包；
 * - 卸载永远保留业务数据表（D03 红线），未确认残留绝不得报告为成功；
 * - 同一工作目录的操作先排队取文件锁，再取生命周期租约。
 *
 * @phpstan-import-type JournalEntry from PackageJournal
 */
final class PackageExecutor
{
    private const DATA_POLICIES = ['keep', 'export-delete', 'delete'];
    private const STAGE_COMMITTED = 'committed';

    private readonly PackageTrustStore $trustStore;

    private readonly LifecycleLeasePort $leasePort;

    private readonly AssemblyPort $assemblyPort;

    /** @var list<string> 最近一次执行的锁轨迹（供测试验证冻结加锁顺序） */
    private array $lockTrace = [];

    public function __construct(
        private readonly PluginRegistry $registry,
        private readonly string $repoRoot,
        private readonly string $pluginDir,
        private readonly string $workDir,
        private readonly ?PluginDatabaseFacts $databaseFacts,
        private readonly string $buildManifest,
        ?PackageTrustStore $trustStore = null,
        private readonly ?LifecycleQueue $queue = null,
        ?LifecycleLeasePort $leasePort = null,
        private readonly ?MigrationPort $migrationPort = null,
        ?AssemblyPort $assemblyPort = null,
        private readonly string $executorId = 'package-ops',
        private readonly ?LifecycleAuthorization $authorization = null,
    ) {
        if ($registry instanceof DbalPluginRegistry
            && ($leasePort === null || $migrationPort === null || $assemblyPort === null)) {
            throw new \InvalidArgumentException('real database lifecycle execution requires explicit lease, migration, and persistent assembly ports');
        }
        $this->trustStore = $trustStore ?? PackageTrustStore::forRepo($repoRoot, $buildManifest);
        $this->leasePort = $leasePort ?? new MemoryLeasePort();
        $this->assemblyPort = $assemblyPort ?? new ContractAssemblyPort(pluginRoot: $pluginDir);
    }

    /** 插件兼容性按账本实际连接的数据库判断；不是 PostgreSQL 或 MySQL 返回 null。 */
    public static function databaseDriver(Connection $connection): ?string
    {
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            return 'mysql';
        }

        return $platform instanceof PostgreSQLPlatform ? 'pgsql' : null;
    }

    /** 1.0 没有开放插件迁移的恢复流程：带迁移的包本身合规也不安装；允许安装时返回 null。 */
    public static function migrationRefusal(PluginPackageManifest $manifest): ?string
    {
        return $manifest->migrations === null
            ? null
            : PackageText::message('archive_migrations_unsupported', ['subject' => $manifest->app . ' ' . $manifest->version]);
    }

    /** @return list<string> */
    public function lastLockTrace(): array
    {
        return $this->lockTrace;
    }

    /**
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, release_id?: ?string, state?: ?string, recovery_required?: bool, migration_committed?: bool, rolled_back?: bool}
     */
    public function install(
        string $zipFile,
        ?string $sha256,
        ?string $signatureFile = null,
        bool $allowUnsigned = false,
    ): array {
        return $this->applyPackage($zipFile, $sha256, $signatureFile, $allowUnsigned, 'install');
    }

    /**
     * 开箱即用「安装并启用」两步拆解：先安装至 disabled，验收后再 enable；
     * 第二步失败保留 disabled 状态，不得要求重复下载安装。
     *
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, installed: bool, enabled: bool, state: ?string}
     */
    public function installAndEnable(
        string $zipFile,
        ?string $sha256,
        ?string $signatureFile = null,
        bool $allowUnsigned = false,
    ): array {
        $installResult = $this->install($zipFile, $sha256, $signatureFile, $allowUnsigned);
        if ($installResult['result'] !== 'ok' || $installResult['app'] === null) {
            return array_merge($installResult, [
                'installed' => false,
                'enabled' => false,
                'state' => $installResult['state'] ?? null,
            ]);
        }
        $app = $installResult['app'];
        $enableResult = $this->enable($app);
        if ($enableResult['result'] !== 'ok') {
            return [
                'result' => 'failed',
                'app' => $app,
                'version' => $installResult['version'],
                'stage' => 'enable',
                'problems' => $enableResult['problems'],
                'sha256_verified' => $installResult['sha256_verified'],
                'signature_verified' => $installResult['signature_verified'],
                'data_removed' => false,
                'error_code' => $enableResult['error_code'],
                'installed' => true,
                'enabled' => false,
                'state' => PluginState::Disabled->value,
            ];
        }

        return [
            'result' => 'ok',
            'app' => $app,
            'version' => $installResult['version'],
            'stage' => 'done',
            'problems' => [],
            'sha256_verified' => $installResult['sha256_verified'],
            'signature_verified' => $installResult['signature_verified'],
            'data_removed' => false,
            'error_code' => null,
            'installed' => true,
            'enabled' => true,
            'state' => PluginState::Enabled->value,
        ];
    }

    /**
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, release_id?: ?string, state?: ?string, recovery_required?: bool, migration_committed?: bool, rolled_back?: bool}
     */
    public function upgrade(
        string $zipFile,
        ?string $sha256,
        ?string $signatureFile = null,
        bool $allowUnsigned = false,
    ): array {
        return $this->applyPackage($zipFile, $sha256, $signatureFile, $allowUnsigned, 'upgrade');
    }

    /**
     * 启用插件（disabled -> enabled）：核对文件仍是安装时的那一份、依赖已启用且契约产物一致，再事务递增 state_version。
     *
     * @return array{result: string, app: string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, state: ?string}
     */
    public function enable(string $app): array
    {
        if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $app) !== 1) {
            return $this->failState($app, null, 'gate', [PackageText::message('executor_enable_invalid_app')], ErrorCodeRegistry::VALIDATION_FAILED);
        }

        return $this->guarded(
            fn (LifecycleLockGuard $guard): array => $this->enableWithinLease($app, $guard),
            fn (string $stage, array $problems, string $code): array => $this->failState($app, null, $stage, $problems, $code),
        );
    }

    /**
     * 停用插件（enabled -> disabled）：校验反向依赖，事务提交后 0 延迟撤销执行资格。
     *
     * @return array{result: string, app: string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, state: ?string}
     */
    public function disable(string $app): array
    {
        return $this->guarded(
            fn (LifecycleLockGuard $guard): array => $this->disableWithinLease($app, $guard),
            fn (string $stage, array $problems, string $code): array => $this->failState($app, null, $stage, $problems, $code),
        );
    }

    /**
     * 先排队取工作目录文件锁，再取 L2 租约；两者都随动作结束释放。
     *
     * @template T
     * @param \Closure(LifecycleLockGuard, LifecycleLease): T $action
     * @param \Closure(string, list<string>, string): T $refuse 取不到锁或动作中途失租时的失败回执
     * @return T
     */
    private function guarded(\Closure $action, \Closure $refuse): mixed
    {
        try {
            $lock = PackageLifecycleLock::acquire($this->workDir, $this->pluginDir);
        } catch (\Throwable $error) {
            return $refuse->__invoke('journal', [PackageText::message('cli_operation_interrupted', ['message' => $error->getMessage()])], ErrorCodeRegistry::INTERNAL_ERROR);
        }
        $guard = new LifecycleLockGuard($this->leasePort);
        try {
            return $action->__invoke($guard, $guard->acquireLease());
        } catch (LifecycleException $error) {
            return $refuse->__invoke($error->stage, $error->problems !== [] ? $error->problems : [$error->getMessage()], $error->errorCode);
        } finally {
            $guard->releaseLease();
            $this->lockTrace = $guard->trace();
            $lock->release();
        }
    }

    /**
     * 卸载插件（D03 红线：永远保留业务数据表与迁移历史快照，任何 purge_data/delete 一律返回 PLUGIN_PURGE_FORBIDDEN）。
     *
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, release_id?: ?string, state?: ?string, recovery_required?: bool, migration_committed?: bool, rolled_back?: bool}
     */
    public function uninstall(string $app, string $dataPolicy = 'keep'): array
    {
        if ($this->isLocked()) {
            return $this->fail($app, null, 'gate', ['编译版或生产宿主不执行插件卸载'], false, ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN);
        }
        if (!in_array($dataPolicy, self::DATA_POLICIES, true)) {
            return $this->fail($app, null, 'gate', ['数据处理口径必须是 keep|export-delete|delete'], false, ErrorCodeRegistry::VALIDATION_FAILED);
        }
        // D03 硬红线：普通卸载严禁删表，任何非 keep 策略一律返回 PLUGIN_PURGE_FORBIDDEN
        if ($dataPolicy !== 'keep') {
            return $this->fail(
                $app,
                $this->registry->installedVersion($app),
                'gate',
                [
                    ErrorText::forCode(ErrorCodeRegistry::PLUGIN_PURGE_FORBIDDEN),
                    '已按 ' . $dataPolicy . ' 选择数据处理，但删数据要连库，由迁移执行器另行执行，本次未动插件数据',
                ],
                false,
                ErrorCodeRegistry::PLUGIN_PURGE_FORBIDDEN,
            );
        }

        return $this->guarded(
            fn (LifecycleLockGuard $guard, LifecycleLease $lease): array => $this->runUninstall($app, $guard, $lease),
            fn (string $stage, array $problems, string $code): array => $this->fail($app, null, $stage, $problems, false, $code),
        );
    }

    /**
     * 离线清理尚未开放：没有装配任何入口，也没有可核实的恢复流程，任何调用都在动数据前拒绝。
     *
     * @return array{result: string, app: string, version: ?string, stage: string, problems: list<string>, purged_objects: list<string>, error_code: ?string, recovery_required: bool}
     */
    public function purgeOffline(string $app): array
    {
        return [
            'result' => 'failed',
            'app' => $app,
            'version' => $this->registry->installedVersion($app),
            'stage' => 'gate',
            'problems' => [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN)],
            'purged_objects' => [],
            'error_code' => ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN,
            'recovery_required' => false,
        ];
    }

    /**
     * 串行认领统一申请队列中的待执行申请并执行，同步回写阶段、回执、错误码与终态。
     *
     * @return array{claimed: bool, task: ?LifecycleTask, result: ?array<string, mixed>}
     */
    public function claimAndExecute(?string $publicId = null): array
    {
        $queue = $this->queue;
        if ($queue === null) {
            return ['claimed' => false, 'task' => null, 'result' => null];
        }

        return $this->guarded(
            fn (LifecycleLockGuard $guard, LifecycleLease $lease): array => $this->claimWithinLease($queue, $publicId, $guard, $lease),
            fn (string $stage, array $problems, string $code): array => [
                'claimed' => false,
                'task' => null,
                'result' => $this->fail(null, null, $stage, $problems, false, $code),
            ],
        );
    }

    /** @return array{claimed: bool, task: ?LifecycleTask, result: ?array<string, mixed>} */
    private function claimWithinLease(LifecycleQueue $queue, ?string $publicId, LifecycleLockGuard $guard, LifecycleLease $lease): array
    {
        $task = null;
        try {
            $task = $queue->claim($this->executorId, $lease->fenceToken, $publicId);
            if ($task === null) {
                return ['claimed' => false, 'task' => null, 'result' => null];
            }
            $queue->updateProgress($task->publicId, $lease->fenceToken, [
                'stage' => 'running',
                'progress' => 15,
                // 日志只在这个工作目录里，恢复时据此确认「没有日志」等于没有遗留
                'recovery_ref' => $this->workReference(),
            ]);
            $result = $this->dispatchTask($task, $guard, $lease);
            $guard->assertLeaseValid();

            $succeeded = ($result['result'] ?? 'failed') === 'ok';
            $recoveryRequired = ($result['recovery_required'] ?? false) === true;
            $finishedTask = $queue->finish(
                $task->publicId,
                $lease->fenceToken,
                $succeeded ? LifecycleTask::STATE_SUCCEEDED : LifecycleTask::STATE_FAILED,
                [
                    'stage' => is_string($result['stage'] ?? null) ? $result['stage'] : 'done',
                    'progress' => $succeeded ? 100 : 0,
                    'rolled_back' => !$succeeded && !$recoveryRequired
                        && (($result['migration_committed'] ?? false) !== true)
                        && (($result['rolled_back'] ?? true) === true),
                    'recovery_required' => $recoveryRequired,
                    'release_id' => is_string($result['release_id'] ?? null) ? $result['release_id'] : null,
                    'error_code' => is_string($result['error_code'] ?? null) ? $result['error_code'] : null,
                    'error_message' => is_array($result['problems'] ?? null) && $result['problems'] !== []
                        ? implode('; ', array_map(static fn (mixed $v): string => is_string($v) ? $v : '', $result['problems']))
                        : null,
                ],
            );

            return ['claimed' => true, 'task' => $finishedTask, 'result' => $result];
        } catch (LifecycleException $error) {
            if ($task !== null) {
                try {
                    // 失租时只留「待恢复」，不写失败终态；已被接管的旧执行器会被队列拒绝
                    $leaseLost = $error->errorCode === ErrorCodeRegistry::LIFECYCLE_LEASE_LOST;
                    $task = $queue->finish($task->publicId, $lease->fenceToken, $leaseLost ? LifecycleTask::STATE_RECOVERING : LifecycleTask::STATE_FAILED, [
                        // 提交后才失租的申请靠 committed 阶段判定结局，不能被覆盖
                        'stage' => $leaseLost ? $queue->find($task->publicId)?->stage : $error->stage,
                        'recovery_required' => $leaseLost || $error->recoveryRequired,
                        'error_code' => $error->errorCode,
                        'error_message' => $error->getMessage(),
                    ]);
                } catch (\Throwable) {
                    // 租约已丢失时由新执行器接管，不再强写
                }
            }

            return [
                'claimed' => $task !== null,
                'task' => $task,
                'result' => $this->fail($task?->targetCode, null, $error->stage, $error->problems !== [] ? $error->problems : [$error->getMessage()], false, $error->errorCode),
            ];
        }
    }

    /**
     * 真实恢复流程（P0-04）：
     * 校验租约证明无活跃执行器 -> 读取 journal 回执并与真实数据库账本/申请对账 ->
     * 确定性回滚或标记 broken/recovery_required -> 任何未确认残留绝不报成功。
     *
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, notes: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, recovery_required?: bool}
     */
    public function recover(): array
    {
        return $this->guarded(
            fn (LifecycleLockGuard $guard, LifecycleLease $lease): array => $this->runRecover($guard, $lease),
            static fn (string $stage, array $problems, string $code): array => [
                'result' => 'failed',
                'app' => null,
                'version' => null,
                'stage' => 'recover',
                'problems' => $problems,
                'notes' => [],
                'sha256_verified' => false,
                'signature_verified' => false,
                'data_removed' => false,
                'error_code' => $code,
                'recovery_required' => true,
            ],
        );
    }

    /**
     * 查询数据库注册表、文件系统与当前激活装配代次的一致状态（含派生运行态）。
     *
     * @return list<array{code: string, name: string, version: string, state: string, desired_state: string, state_version: int, is_executable: bool, active_release_id: ?string, runtime_state: string, last_error_code: ?string}>
     */
    public function status(?string $app = null): array
    {
        $activeRelease = $this->assemblyPort->currentReleaseId();
        $pendingApps = [];
        $journal = $this->journal();
        foreach ($journal->pendingIds() as $id) {
            $entry = $journal->readEntry($id);
            if ($entry === null) {
                $pendingApps['*'] = true;
            } elseif ($entry['app'] !== '') {
                $pendingApps[$entry['app']] = true;
            }
        }

        $records = [];
        if ($this->registry instanceof LifecycleRegistry) {
            if ($app !== null) {
                $one = $this->registry->pluginRecord($app);
                if ($one !== null) {
                    $records[] = $one;
                }
            } else {
                $records = $this->registry->allRecords();
            }
        } else {
            $versions = $this->registry->installedVersions();
            foreach ($versions as $code => $version) {
                if ($app !== null && $code !== $app) {
                    continue;
                }
                $records[] = new PluginRecord(
                    code: $code,
                    name: $code,
                    version: $version,
                    state: PluginState::Enabled,
                    desiredState: PluginState::Enabled,
                );
            }
        }

        $items = [];
        foreach ($records as $record) {
            $runtimeState = $this->deriveRuntimeState($record, $activeRelease, isset($pendingApps[$record->code]) || isset($pendingApps['*']));
            $items[] = [
                'code' => $record->code,
                'name' => $record->name,
                'version' => $record->version,
                'state' => $record->state->value,
                'desired_state' => $record->desiredState->value,
                'state_version' => $record->stateVersion,
                'is_executable' => $record->isExecutable() && $runtimeState === PluginRuntimeState::Ready,
                'active_release_id' => $record->activeReleaseId,
                'runtime_state' => $runtimeState->value,
                'last_error_code' => $record->lastErrorCode,
            ];
        }

        return $items;
    }

    private function deriveRuntimeState(PluginRecord $record, ?string $activeRelease, bool $hasPendingJournal): PluginRuntimeState
    {
        if ($record->state === PluginState::Broken || $record->state->isTransitioning() || $hasPendingJournal) {
            return PluginRuntimeState::RecoveryRequired;
        }
        if ($record->state === PluginState::Uninstalled) {
            return PluginRuntimeState::Blocked;
        }
        if (!is_dir($this->pluginDir . '/' . $record->code)) {
            return PluginRuntimeState::FilesMissing;
        }
        // 其他插件安装后当前代次必然变化，按代次内登记的本插件内容判断，不比较代次号
        if ($activeRelease !== null && $this->assemblyPort instanceof FileAssemblyPort) {
            $releasePlugin = $this->assemblyPort->releasePluginState($activeRelease, $record->code);
            $pluginRoot = $this->pluginDir . '/' . $record->code;
            $actualContent = is_dir($pluginRoot) ? FileAssemblyPort::treeContentHash($pluginRoot) : '';
            if ($releasePlugin === null
                || ($record->manifestSha256 !== '' && !hash_equals($releasePlugin['manifest_sha256'], $record->manifestSha256))
                || !hash_equals($releasePlugin['content_sha256'], $actualContent)) {
                return PluginRuntimeState::AssemblyMismatch;
            }
        }
        if ($record->state === PluginState::Disabled) {
            return PluginRuntimeState::Blocked;
        }

        return PluginRuntimeState::Ready;
    }

    /** @return array<string, mixed> */
    private function dispatchTask(LifecycleTask $task, LifecycleLockGuard $guard, LifecycleLease $lease): array
    {
        $payload = $task->payload;
        $zip = is_string($payload['zip'] ?? null) ? $payload['zip'] : '';
        $sha = is_string($payload['sha256'] ?? null) ? $payload['sha256'] : null;
        $sig = is_string($payload['signature'] ?? null) ? $payload['signature'] : null;
        $allowUnsigned = ($payload['allow_unsigned'] ?? false) === true;

        if (!in_array($task->actorType, ['user', 'cli', 'deployment'], true)
            || trim($task->actorRef) === ''
            || preg_match('/^[a-f0-9]{64}$/', $task->requestHash) !== 1) {
            return $this->fail($task->targetCode, $task->toVersion, 'claim', ['request actor or digest missing; refusing execution'], false, ErrorCodeRegistry::VALIDATION_FAILED);
        }
        // 申请登记后可能已撤权或退出登录；没有授权核对端口时同样拒绝网页申请
        if ($task->actorType === 'user' && $this->authorization?->permits($task) !== true) {
            return $this->fail($task->targetCode, $task->toVersion ?? $task->fromVersion, 'claim', [ErrorText::detail('package_request_revoked')], false, ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN);
        }

        if (in_array($task->kind, ['plugin_install', 'install', 'plugin_upgrade', 'upgrade'], true)) {
            $invalid = $this->validateQueuedPackageInput($task, $zip, $sha);
            if ($invalid !== null) {
                return $invalid;
            }
        }

        return match ($task->kind) {
            'plugin_install', 'install' => $this->applyPackageWithGuard($zip, $sha, $sig, $allowUnsigned, 'install', $guard, $lease, $task),
            'plugin_upgrade', 'upgrade' => $this->applyPackageWithGuard($zip, $sha, $sig, $allowUnsigned, 'upgrade', $guard, $lease, $task),
            'plugin_uninstall', 'uninstall' => $task->purgeRequested
                ? $this->fail($task->targetCode, $task->fromVersion, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_PURGE_FORBIDDEN)], false, ErrorCodeRegistry::PLUGIN_PURGE_FORBIDDEN)
                : $this->runUninstall($task->targetCode, $guard, $lease, $task),
            'plugin_enable', 'enable' => $this->enableWithinLease($task->targetCode, $guard),
            'plugin_disable', 'disable' => $this->disableWithinLease($task->targetCode, $guard),
            'plugin_recover', 'recover' => $this->runRecover($guard, $lease),
            default => $this->fail($task->targetCode, null, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN)], false, ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN),
        };
    }

    /**
     * 认领后复核申请单锁定的目标、版本、包摘要与签名输入。
     * 这一步防止 DB 队列跨进程恢复后载荷被替换或申请字段与真实包不一致。
     *
     * @return array<string, mixed>|null
     */
    private function validateQueuedPackageInput(LifecycleTask $task, string $zip, ?string $sha): ?array
    {
        if ($zip === '' || !is_file($zip)) {
            return $this->fail($task->targetCode, $task->toVersion, 'claim', ['controlled package reference missing or no longer exists'], false, ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID);
        }
        $actualDigest = hash_file('sha256', $zip);
        if (!is_string($actualDigest)) {
            return $this->fail($task->targetCode, $task->toVersion, 'claim', ['cannot re-verify package sha256'], false, ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID);
        }
        // 没登记摘要就无从确认是不是当初那个包；--sha256 是操作者另给的预期值，可以没有
        foreach ([$task->packageSha256 ?? '', $task->payload['package_sha256'] ?? '', $sha ?? $actualDigest] as $expected) {
            if (!is_string($expected) || !hash_equals($actualDigest, strtolower($expected))) {
                return $this->fail($task->targetCode, $task->toVersion, 'claim', ['registered package digest does not match actual file'], false, ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID);
            }
        }
        $inspection = PackageArchive::inspectStandardRelease($zip, $actualDigest);
        if ($inspection['manifest'] === null || $inspection['problems'] !== []) {
            return $this->fail($task->targetCode, $task->toVersion, 'claim', $inspection['problems'], true, $inspection['error_code'] ?? ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID);
        }
        $manifest = $inspection['manifest'];
        $refusal = self::migrationRefusal($manifest);
        if ($refusal !== null) {
            return $this->fail($task->targetCode, $manifest->version, 'claim', [$refusal], true, ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN);
        }
        if ($manifest->app !== $task->targetCode) {
            return $this->fail($task->targetCode, $manifest->version, 'claim', ['request target does not match plugin identity in package'], true, ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID);
        }
        if ($task->toVersion !== null && $task->toVersion !== '' && $manifest->version !== $task->toVersion) {
            return $this->fail($task->targetCode, $manifest->version, 'claim', ['request target version does not match package manifest version'], true, ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID);
        }
        if (!$this->taskSignatureInputValid($task)) {
            return $this->fail($task->targetCode, $manifest->version, 'claim', ['registered signature input missing or inconsistent with payload'], true, ErrorCodeRegistry::PLUGIN_SIGNATURE_INVALID);
        }

        return null;
    }

    private function taskSignatureInputValid(LifecycleTask $task): bool
    {
        $signature = $task->payload['signature'] ?? null;
        $allowUnsigned = ($task->payload['allow_unsigned'] ?? false) === true;
        $registeredKid = $task->signatureKeyId ?? '';
        if (($task->payload['signature_key_id'] ?? '') !== $registeredKid) {
            return false;
        }
        if ($signature === null) {
            // 登记过签名人却没了签名，不能当成未签名包放行
            return $allowUnsigned && $registeredKid === '';
        }
        if (!is_string($signature) || !is_file($signature)) {
            return false;
        }
        $raw = file_get_contents($signature);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) && $registeredKid !== '' && ($decoded['kid'] ?? null) === $registeredKid;
    }

    /** @return array{result: string, app: string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, state: ?string} */
    private function enableWithinLease(string $app, LifecycleLockGuard $guard): array
    {
        if ($this->unsettled($guard, $app) !== []) {
            return $this->failState($app, null, 'journal', [PackageText::message('executor_enable_pending_journal')], ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED);
        }
        $snapshot = $this->registry->snapshot($app);
        if ($snapshot === null || $snapshot->state === PluginState::Uninstalled->value) {
            return $this->failState($app, null, 'gate', [PackageText::message('executor_plugin_not_installed', ['app' => $app])], ErrorCodeRegistry::PLUGIN_NOT_INSTALLED);
        }
        $version = $snapshot->version;
        $state = PluginState::tryFromStorage($snapshot->state);
        if ($state !== PluginState::Disabled && $state !== PluginState::Enabled) {
            return $this->failState($app, $version, 'gate', [PackageText::message('executor_enable_state_invalid', ['app' => $app])], ErrorCodeRegistry::PLUGIN_STATE_INVALID);
        }
        $pluginPath = $this->pluginDir . '/' . $app;
        if (is_link($pluginPath) || !is_file($pluginPath . '/manifest.json')) {
            return $this->failState($app, $version, 'gate', [PackageText::message('executor_enable_plugin_dir_missing', ['app' => $app])], ErrorCodeRegistry::PLUGIN_FILES_MISSING);
        }
        $raw = (string) file_get_contents($pluginPath . '/manifest.json');
        $manifest = PluginPackageManifest::parse($raw)['manifest'];
        if ($manifest === null || $manifest->app !== $app || $manifest->version !== $version
            || !hash_equals($snapshot->manifestSha256, hash('sha256', $raw))) {
            return $this->failState($app, $version, 'gate', [PackageText::message('executor_enable_manifest_mismatch', ['app' => $app])], ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID);
        }
        $gate = $this->gateProblems('enable', $manifest, $version, $pluginPath, null);
        if ($gate['problems'] !== []) {
            return $this->failState($app, $version, 'gate', $gate['problems'], $gate['error_code'] ?? ErrorCodeRegistry::PLUGIN_VERSION_INCOMPATIBLE);
        }
        foreach (array_keys($manifest->requires) as $dependency) {
            if (!$this->registry->isExecutable($dependency)) {
                return $this->failState($app, $version, 'gate', [PackageText::message('executor_enable_dependency_disabled', ['app' => $dependency])], ErrorCodeRegistry::PLUGIN_DEPENDENCY_MISSING);
            }
        }
        $mismatches = $this->assemblyPort->verifyCurrent($this->repoRoot);
        if ($mismatches !== []) {
            return $this->failState($app, $version, 'collect', $mismatches, ErrorCodeRegistry::ASSEMBLY_MISMATCH);
        }
        if ($state === PluginState::Enabled) {
            return $this->okState($app, $version, PluginState::Enabled->value);
        }
        $guard->assertLeaseValid();
        if ($this->registry instanceof LifecycleRegistry) {
            $this->registry->transitionState($app, PluginState::Enabled, ['desired_state' => PluginState::Enabled, 'last_error_code' => null], $guard->currentLease());
        } else {
            $this->registry->recordEnable($app, $snapshot->stateVersion);
        }
        if ($this->registry->enabledVersion($app) !== $version) {
            return $this->failState($app, $version, 'enable', [PackageText::message('executor_enable_state_changed', ['app' => $app])], ErrorCodeRegistry::STALE_VERSION);
        }

        return $this->okState($app, $version, PluginState::Enabled->value);
    }

    /** @return array{result: string, app: string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, state: ?string} */
    private function disableWithinLease(string $app, LifecycleLockGuard $guard): array
    {
        if (!$this->registry instanceof LifecycleRegistry) {
            return $this->failState($app, null, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN)], ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN);
        }
        $record = $this->registry->pluginRecord($app);
        if ($record === null || $record->state === PluginState::Uninstalled) {
            return $this->failState($app, null, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_NOT_INSTALLED)], ErrorCodeRegistry::PLUGIN_NOT_INSTALLED);
        }
        if ($record->state === PluginState::Disabled) {
            return $this->failState($app, $record->version, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_ALREADY_DISABLED)], ErrorCodeRegistry::PLUGIN_ALREADY_DISABLED);
        }
        if ($record->state !== PluginState::Enabled) {
            return $this->failState($app, $record->version, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_STATE_INVALID)], ErrorCodeRegistry::PLUGIN_STATE_INVALID);
        }
        $blocked = $this->dependentsOf($app);
        if ($blocked !== []) {
            return $this->failState($app, $record->version, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_DEPENDENCY_BLOCKED) . ': ' . implode(',', $blocked)], ErrorCodeRegistry::PLUGIN_DEPENDENCY_BLOCKED);
        }
        $guard->assertLeaseValid();
        $next = $this->registry->transitionState($app, PluginState::Disabled, ['desired_state' => PluginState::Disabled, 'last_error_code' => null], $guard->currentLease());

        return $this->okState($app, $next->version, $next->state->value);
    }

    /**
     * 动作前账本快照与 backup 路径先于改名写进 journal：装配发布并落盘 committed 之前，
     * 失败或进程中断一律回滚目录、账本与装配；committed 之后只向前清备份，未结案一律报失败。
     *
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, release_id?: ?string, state?: ?string, recovery_required?: bool, migration_committed?: bool, rolled_back?: bool}
     */
    private function runUninstall(string $app, LifecycleLockGuard $guard, LifecycleLease $lease, ?LifecycleTask $task = null): array
    {
        if ($this->isLocked()) {
            return $this->fail($app, null, 'gate', ['compiled or production host refuses plugin uninstall'], false, ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN);
        }
        $journal = $this->journal($lease);
        $unsettled = $this->unsettled($guard, $app);
        if ($unsettled !== []) {
            return $this->fail($app, null, 'journal', $unsettled, false, ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED);
        }
        $snapshot = $this->registry->snapshot($app);
        $current = $this->registry->installedVersion($app);
        if ($snapshot === null || $current === null) {
            return $this->fail($app, null, 'gate', ['插件未安装：' . $app], false, ErrorCodeRegistry::PLUGIN_NOT_INSTALLED);
        }
        // 申请排队期间插件可能已被重装或升级，迟到的申请不得卸载新的一代
        if ($task?->expectedStateVersion !== null && $snapshot->stateVersion !== $task->expectedStateVersion) {
            return $this->fail($app, $current, 'gate', [PackageText::message('executor_enable_state_changed', ['app' => $app])], false, ErrorCodeRegistry::STALE_VERSION);
        }
        $state = PluginState::tryFromStorage($snapshot->state);
        if ($state !== PluginState::Enabled && $state !== PluginState::Disabled) {
            $code = $state === PluginState::Broken ? ErrorCodeRegistry::PLUGIN_BROKEN : ErrorCodeRegistry::PLUGIN_STATE_INVALID;

            return $this->fail($app, $current, 'gate', [ErrorText::forCode($code)], false, $code);
        }
        $pluginPath = $this->pluginDir . '/' . $app;
        if (!is_dir($pluginPath)) {
            return $this->fail($app, $current, 'gate', ['插件有安装记录但运行目录缺失：' . $pluginPath], false, ErrorCodeRegistry::PLUGIN_FILES_MISSING);
        }
        // 停用中的依赖方也算：卸载后它再也启用不了
        $installedRequires = PluginInstalledManifests::requires($this->pluginDir, $this->registry->installedVersions());
        if ($installedRequires === null) {
            return $this->fail($app, $current, 'gate', [PackageText::message('installed_requires_unavailable')], false, ErrorCodeRegistry::PLUGIN_FILES_MISSING);
        }
        $reverseCheck = PluginCompatibility::checkReverseDependencies($app, $installedRequires);
        if (!$reverseCheck['ok']) {
            return $this->fail($app, $current, 'gate', $reverseCheck['problems'], false, $reverseCheck['error_code']);
        }

        try {
            $this->assemblyPort->sealCurrent($this->repoRoot);
        } catch (LifecycleException $error) {
            return $this->fail($app, $current, $error->stage, $error->problems, false, $error->errorCode);
        }

        try {
            $id = $journal->begin('uninstall', $app, 'keep', $pluginPath, $snapshot);
            $journal->bindRequest($id, $task?->publicId, $lease->fenceToken);
        } catch (\Throwable $error) {
            return $this->fail($app, $current, 'journal', ['操作中断：' . $error->getMessage()], false);
        }

        $backup = $this->workDir . '/backup-' . $app . '-' . $id;
        $previousRelease = $this->assemblyPort->currentReleaseId();
        $committed = false;
        $stage = 'remove';
        $pending = [];
        try {
            $guard->assertLeaseValid();
            if ($this->registry instanceof LifecycleRegistry) {
                if ($state === PluginState::Enabled) {
                    $this->transition($journal, $id, $guard, $app, PluginState::Disabled, ['desired_state' => PluginState::Disabled]);
                }
                $this->transition($journal, $id, $guard, $app, PluginState::Uninstalling, ['last_request_id' => $task?->id]);
            }
            $journal->setPaths($id, backup: $backup);
            SafeFs::moveGuarded($pluginPath, $backup, [$this->pluginDir], [$this->workDir]);
            $journal->recordFileStep($id, 'backup', $backup, 'committed');
            $journal->mark($id, 'removed');

            $guard->assertLeaseValid();
            if ($this->registry instanceof LifecycleRegistry) {
                $retained = array_map(static fn (OwnershipRecord $entry): string => $entry->objectName, $this->registry->ownedObjects($app));
                $this->registry->markObjectsState($app, OwnershipRecord::STATE_RETAINED, $guard->currentLease());
                $this->transition($journal, $id, $guard, $app, PluginState::Uninstalled, [
                    'desired_state' => PluginState::Disabled,
                    'resume_state' => null,
                    'active_release_id' => null,
                    'pending_release_id' => null,
                    'residue' => ['retained_objects' => $retained, 'data_retained' => true],
                    'last_error_code' => null,
                ]);
            } else {
                $this->registry->recordUninstall($app, false);
            }

            $stage = 'collect';
            $releaseId = $this->publish($journal, $id, $guard, $previousRelease, $pending);
            $stage = 'commit';
            $journal->mark($id, 'committed');
            $committed = true;
            $this->markCommitted($task, $lease);
            SafeFs::removeTreeGuarded($backup, [$this->workDir]);
            $journal->mark($id, 'purged');
            if (!$journal->finish($id)) {
                throw new \RuntimeException(PackageText::message('journal_not_closed'));
            }

            $result = $this->report('ok', $app, $current, 'done', [], false, false, false);
            $result['state'] = PluginState::Uninstalled->value;
            $result['release_id'] = $releaseId;
            $result['recovery_required'] = false;

            return $result;
        } catch (\Throwable $error) {
            $problems = array_merge($pending, ['操作中断：' . $error->getMessage()]);
            $errorCode = $error instanceof LifecycleException ? $error->errorCode : null;
            $leaseLost = $errorCode === ErrorCodeRegistry::LIFECYCLE_LEASE_LOST || !$this->leasePort->verify($lease);
            if (!$leaseLost && !$committed) {
                $problems = array_merge($problems, $this->rollBack($id, $lease, $previousRelease));
            }
            // 失租后不再回写任何共享状态，journal 留给持新 fence 的执行器收口
            $unsettled = $journal->isPending($id);
            if ($unsettled) {
                $problems[] = PackageText::message('journal_retained', ['id' => $id]);
            }
            $failed = $this->fail($app, $current, $stage, array_values(array_unique($problems)), false, match (true) {
                $leaseLost => ErrorCodeRegistry::LIFECYCLE_LEASE_LOST,
                $unsettled => ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED,
                default => $errorCode,
            });
            $failed['recovery_required'] = $unsettled;

            return $failed;
        }
    }

    /**
     * L4 装配与受控发布：激活前复核 L2 租约，租约丢失绝不得激活新制品。
     *
     * @param list<string> $problems 装配端口给出的失败原因
     */
    private function publish(PackageJournal $journal, string $id, LifecycleLockGuard $guard, ?string $previousRelease, array &$problems): ?string
    {
        $guard->enterPublish();
        try {
            $candidate = $this->assemblyPort->buildCandidate($this->repoRoot);
            if (!$candidate->succeeded || $candidate->releaseId === null) {
                $problems = $candidate->problems;
                throw new LifecycleException($candidate->errorCode ?? ErrorCodeRegistry::ASSEMBLY_INTEGRITY_FAILED, 'collect', [...$candidate->problems, PackageText::message('contract_collect_failed')]);
            }
            $guard->assertLeaseValid();
            $activated = $this->activateFenced($guard, $candidate->releaseId, $previousRelease);
            $journal->recordAssembly($id, $activated);
            if (!$activated->succeeded) {
                $problems = $activated->problems;
                throw new LifecycleException($activated->errorCode ?? ErrorCodeRegistry::ASSEMBLY_MISMATCH, 'collect', $activated->problems);
            }

            return $activated->releaseId;
        } finally {
            $guard->leavePublish();
        }
    }

    /**
     * 原地回滚与中断恢复走同一条 journal 路径：先目录、再账本、最后切回动作前的装配代次，全部成功才结案。
     *
     * @return list<string> 未能回滚的原因
     */
    private function rollBack(string $id, LifecycleLease $lease, ?string $previousRelease): array
    {
        $problems = [];
        $journal = $this->journal($lease, function () use ($lease, $previousRelease, &$problems): bool {
            try {
                $receipt = $this->leasePort->fenced($lease, fn (): AssemblyReceipt => $this->assemblyPort->rollbackTo($previousRelease));
            } catch (\Throwable $error) {
                $problems[] = $error->getMessage();

                return false;
            }
            $problems = $receipt->problems;

            return $receipt->succeeded;
        });
        try {
            // 回滚方向落盘后才许动目录和账本；写不进就原样留给 recover
            $journal->mark($id, 'rollback');
        } catch (\Throwable $error) {
            return [PackageText::message('journal_rollback_mark_failed', ['message' => $error->getMessage()])];
        }
        $outcome = $journal->rollbackDetailed($id);

        return $outcome['status'] === 'rolled_back' ? [] : [...$problems, ...$outcome['notes']];
    }

    /**
     * 登记写后代次，恢复时据此确认账本仍属于本操作。
     *
     * @param array<string, mixed> $patch
     */
    private function transition(PackageJournal $journal, string $id, LifecycleLockGuard $guard, string $app, PluginState $target, array $patch): void
    {
        if ($this->registry instanceof LifecycleRegistry) {
            $journal->recordLedger($id, $this->registry->transitionState($app, $target, $patch, $guard->currentLease())->stateVersion);
        }
    }

    /** 不走七态接口的账本同样登记写后代次。 */
    private function recordSnapshotVersion(PackageJournal $journal, string $id, string $app): void
    {
        $version = $this->registry->snapshot($app)?->stateVersion;
        if ($version !== null) {
            $journal->recordLedger($id, $version);
        }
    }

    /** @return list<string> 同一插件此前未结案的操作 */
    private function unsettled(LifecycleLockGuard $guard, string $app): array
    {
        $journal = $this->recoveryJournal($guard);

        return array_map(
            static fn (string $id): string => PackageText::message('journal_retained', ['id' => $id]),
            $journal->settleApp($app),
        );
    }

    /** 收口用的日志：有宿主契约时装配也回到同一代、原申请写完终态，才删日志。 */
    private function recoveryJournal(LifecycleLockGuard $guard): PackageJournal
    {
        $lease = $guard->currentLease()
            ?? throw new LifecycleException(ErrorCodeRegistry::LIFECYCLE_LEASE_LOST, 'lease', ['L2_LOST']);

        return new PackageJournal(
            $this->workDir,
            $this->pluginDir,
            $this->registry,
            $this->hasHostContract() ? fn (): bool => $this->republish($guard) === [] : null,
            $lease,
            function (string $publicId, bool $committed) use ($lease): void {
                $this->queue?->closeRecovered($publicId, $lease->fenceToken, $committed);
            },
        );
    }

    private function hasHostContract(): bool
    {
        return is_file($this->repoRoot . '/contract/openapi.yaml');
    }

    private function workReference(): string
    {
        return 'work:' . hash('sha256', realpath($this->workDir) ?: $this->workDir);
    }

    /**
     * 成功的操作先记 committed 阶段再删日志，所以本工作目录里找不到日志时，
     * 没有该阶段的申请一定没留下改动；其余情形判断不了，保持待恢复。
     */
    private function closeWithoutJournal(PackageJournal $journal, LifecycleLease $lease): void
    {
        $held = [];
        foreach ($journal->pendingIds() as $id) {
            $entry = $journal->readEntry($id);
            if ($entry === null) {
                return;
            }
            $held[] = $entry['request_public_id'];
        }
        foreach ($this->queue?->listActive() ?? [] as $task) {
            if ($task->state === LifecycleTask::STATE_RECOVERING
                && in_array($task->kind, ['plugin_install', 'plugin_upgrade', 'plugin_uninstall'], true)
                && ($task->recoveryRef === $this->workReference() || ($task->recoveryRef === null && $task->stage === null))
                && !in_array($task->publicId, $held, true)) {
                $this->queue?->closeRecovered($task->publicId, $lease->fenceToken, $task->stage === self::STAGE_COMMITTED);
            }
        }
    }

    private function markCommitted(?LifecycleTask $task, LifecycleLease $lease): void
    {
        if ($task !== null) {
            $this->queue?->updateProgress($task->publicId, $lease->fenceToken, ['stage' => self::STAGE_COMMITTED, 'progress' => 90]);
        }
    }

    /**
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, notes: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, recovery_required: bool}
     */
    private function runRecover(LifecycleLockGuard $guard, LifecycleLease $lease): array
    {
        $journal = $this->recoveryJournal($guard);
        if ($this->registry instanceof MemoryPluginRegistry && !$this->registry->isPersistent() && $journal->pendingIds() !== []) {
            // 无库占位账本证明不了真实登记状态，有日志时只保留现场
            return $this->recoverReport('config', [PackageText::message('operation_ledger_unavailable')], [], ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, true);
        }
        $notes = [];
        $problems = [];
        $unsettled = [];
        $this->queue?->settleInterrupted($lease->fenceToken);

        foreach ($journal->pendingIds() as $id) {
            $guard->assertLeaseValid();
            $entry = $journal->readEntry($id);
            if ($entry !== null && $this->terminalUnmarked($entry)) {
                // 终态已随装配发布写进账本，只差提交标记；绝不按 placed 反删当前插件目录
                $journal->mark($id, 'committed');
            } elseif ($entry !== null && $this->journalMigrationIncomplete($entry, $guard)) {
                // 库结构已前进或结果不明（MySQL 8.4 的 DDL 先于账本隐式提交）：保留现场，等人工核查
                $unsettled[$entry['app']] = true;
                $problems[] = PackageText::message('journal_migration_undetermined', ['id' => $id]);
                $this->markPluginBrokenSafely($entry['app'], ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $lease);
                continue;
            }
            $outcome = $journal->rollbackDetailed($id);
            array_push($notes, ...$outcome['notes']);
            if ($outcome['status'] === 'rolled_back' || $outcome['status'] === 'missing') {
                continue;
            }
            array_push($problems, ...$outcome['problems']);
            $app = $outcome['entry']['app'] ?? '';
            $unsettled[$app] = true;
            // 归属对不上或暂时恢复不了的只留日志重试，不改账本；有未确认残留的才标记损坏
            if ($outcome['status'] === 'recovery_required' && $app !== '') {
                $this->markPluginBrokenSafely($app, ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $lease);
            }
        }
        $recoveryRequired = $unsettled !== [];
        $this->closeWithoutJournal($journal, $lease);

        // 清掉无 journal 的暂存残留
        $leftovers = glob($this->workDir . '/staged-*');
        if ($leftovers !== false) {
            foreach ($leftovers as $dir) {
                // 落位前中断时，暂存目录可能是未结案操作唯一的新版副本
                if (!is_dir($dir) || $journal->isPending(substr(basename($dir), strlen('staged-')))) {
                    continue;
                }
                try {
                    SafeFs::removeTreeGuarded($dir, [$this->workDir]);
                    $notes[] = '清掉无 journal 的暂存目录 ' . $dir;
                } catch (\Throwable $error) {
                    $recoveryRequired = true;
                    $notes[] = '暂存目录清理失败需人工核查 ' . $dir . '：' . $error->getMessage();
                    $problems[] = 'cleanup failed: ' . $dir . ': ' . $error->getMessage();
                }
            }
        }
        // 清掉无 journal 的隔离残留
        $isolations = glob($this->workDir . '/iso-*');
        if ($isolations !== false) {
            foreach ($isolations as $dir) {
                if (!is_dir($dir)) {
                    continue;
                }
                try {
                    SafeFs::removeTreeGuarded($dir, [$this->workDir]);
                    $notes[] = '清掉中断操作的隔离目录 ' . $dir;
                } catch (\Throwable $error) {
                    $recoveryRequired = true;
                    $notes[] = '隔离目录清理失败需人工核查 ' . $dir . '：' . $error->getMessage();
                    $problems[] = 'cleanup failed: ' . $dir . ': ' . $error->getMessage();
                }
            }
        }

        $this->recoverOrphanBackups($notes, $problems, $recoveryRequired);

        // 与真实数据库账本对账：任何仍停留在过渡态或 broken 的插件尝试确定性收口或标 recovery_required
        if ($this->registry instanceof LifecycleRegistry) {
            foreach ($this->registry->allRecords() as $record) {
                // 空键是读不出的日志：说不清属于哪个插件，过渡态账本原样留给人工核对
                if ((isset($unsettled[$record->code]) || isset($unsettled[''])) && $record->state !== PluginState::Broken) {
                    continue;
                }
                if ($record->state === PluginState::Broken) {
                    $recoveryRequired = true;
                    $problems[] = ErrorText::forCode(ErrorCodeRegistry::PLUGIN_BROKEN) . ': ' . $record->code;
                } elseif ($record->state->isTransitioning()) {
                    $pluginPath = $this->pluginDir . '/' . $record->code;
                    if ($record->state === PluginState::Installing && !is_dir($pluginPath)) {
                        $this->registry->transitionState($record->code, PluginState::Uninstalled, ['last_error_code' => null], $lease);
                        $notes[] = 'reconciled installing -> uninstalled: ' . $record->code;
                    } elseif ($record->state === PluginState::Uninstalling && !is_dir($pluginPath)) {
                        $this->registry->transitionState($record->code, PluginState::Uninstalled, ['last_error_code' => null], $lease);
                        $notes[] = 'reconciled uninstalling -> uninstalled: ' . $record->code;
                    } else {
                        $recoveryRequired = true;
                        $this->markPluginBrokenSafely($record->code, ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $lease);
                        $problems[] = ErrorText::forCode(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED) . ': ' . $record->code;
                    }
                }
            }
        }

        if (!$recoveryRequired && $this->hasHostContract()) {
            $problems = array_merge($problems, $this->republish($guard));
        }

        $errorCode = $recoveryRequired
            ? ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED
            : ($problems !== [] ? ErrorCodeRegistry::ASSEMBLY_INTEGRITY_FAILED : null);

        return $this->recoverReport('recover', array_values(array_unique($problems)), $notes, $errorCode, $recoveryRequired);
    }

    /**
     * @param list<string> $problems
     * @param list<string> $notes
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, notes: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, recovery_required: bool}
     */
    private function recoverReport(string $stage, array $problems, array $notes, ?string $errorCode, bool $recoveryRequired): array
    {
        return [
            'result' => $problems === [] && !$recoveryRequired ? 'ok' : 'failed',
            'app' => null,
            'version' => null,
            'stage' => $stage,
            'problems' => $problems,
            'notes' => $notes,
            'sha256_verified' => false,
            'signature_verified' => false,
            'data_removed' => false,
            'error_code' => $errorCode,
            'recovery_required' => $recoveryRequired,
        ];
    }

    /**
     * 按插件目录现状重新装配并激活。
     *
     * @return list<string> 失败原因；空表示已发布
     */
    private function republish(LifecycleLockGuard $guard): array
    {
        $guard->enterPublish();
        try {
            $previous = $this->assemblyPort->currentReleaseId();
            $candidate = $this->assemblyPort->buildCandidate($this->repoRoot);
            if (!$candidate->succeeded || $candidate->releaseId === null) {
                return $candidate->problems === [] ? ['assembly candidate failed'] : $candidate->problems;
            }
            $guard->assertLeaseValid();
            $activated = $this->activateFenced($guard, $candidate->releaseId, $previous);

            return $activated->succeeded ? [] : ($activated->problems === [] ? ['assembly activation failed'] : $activated->problems);
        } finally {
            $guard->leavePublish();
        }
    }

    private function activateFenced(LifecycleLockGuard $guard, string $releaseId, ?string $expectedPrevious): AssemblyReceipt
    {
        $lease = $guard->currentLease()
            ?? throw new LifecycleException(ErrorCodeRegistry::LIFECYCLE_LEASE_LOST, 'lease', ['L2_LOST']);

        return $this->leasePort->fenced($lease, fn (): AssemblyReceipt => $this->assemblyPort->activate($releaseId, $expectedPrevious));
    }

    /**
     * 终态写账本与提交标记落盘之间中断：装配已激活，且账本登记的正是本次代次。
     *
     * @param JournalEntry $entry
     */
    private function terminalUnmarked(array $entry): bool
    {
        if (!in_array($entry['kind'], ['install', 'upgrade'], true)
            || array_intersect(['committed', 'rollback'], $entry['steps']) !== []
            || $entry['release_id'] === null || ($entry['assembly_receipt']['activated'] ?? false) !== true
            || !$this->registry instanceof LifecycleRegistry
            || !is_string($entry['plugin']) || !is_dir($entry['plugin'])) {
            return false;
        }
        $record = $this->registry->pluginRecord($entry['app']);

        return $record !== null
            && in_array($record->state, [PluginState::Disabled, PluginState::Enabled], true)
            && $record->activeReleaseId === $entry['release_id']
            && in_array($record->manifestSha256, array_column($entry['file_receipts'], 'sha256'), true);
    }

    /** @param JournalEntry $entry */
    private function journalMigrationIncomplete(array $entry, LifecycleLockGuard $guard): bool
    {
        // 卸载与清理不跑迁移；已提交的操作只向前收尾
        if (!in_array($entry['kind'], ['install', 'upgrade'], true)
            || (in_array('committed', $entry['steps'], true) && !in_array('rollback', $entry['steps'], true))) {
            return false;
        }
        $receiptCommitted = false;
        $unconfirmed = false;
        $receiptNamespace = null;
        foreach ($entry['migration_receipts'] as $receipt) {
            if (is_string($receipt['namespace'] ?? null) && $receipt['namespace'] !== '') {
                $receiptNamespace = $receipt['namespace'];
            }
            $unconfirmed = $unconfirmed || ($receipt['unconfirmed_residue'] ?? false) === true;
            $receiptCommitted = $receiptCommitted
                || (($receipt['succeeded'] ?? false) === true && ($receipt['applied_versions'] ?? []) !== []);
        }
        // 没走到迁移这一步，账本里的版本都是此前安装留下的
        if (!$receiptCommitted && !$unconfirmed && !in_array('migrating', $entry['steps'], true)) {
            return false;
        }

        // journal 只是线索，迁移账本才是权威：进程可能死在写完账本、写 journal 之前。
        // 账本不可判定、意图未结案或确有 applied 行时，不能声称安全回滚；确定没有 applied 行才允许走文件回滚。
        if ($this->migrationPort instanceof RunnerMigrationPort) {
            [$namespace, $connectionName] = $this->journalMigrationContext($entry, $receiptNamespace);
            if ($namespace !== null) {
                $current = $this->readMigrationBoundary($this->migrationPort, $guard, $namespace, $connectionName);
                $inspection = $this->migrationPort->inspectAppliedMigrations($namespace, $connectionName);
                if ($unconfirmed || $inspection['committed'] === null) {
                    return true;
                }

                return $inspection['committed'] && RunnerMigrationPort::hasAdvanced($entry['migration_boundary'], $current);
            }
        }

        return $receiptCommitted || $unconfirmed;
    }

    /**
     * 在迁移锁内读出此刻的已应用版本；恢复只读不写，未结案的意图留给人工处理。
     *
     * @return ?array{database: string, versions: list<string>}
     */
    private function readMigrationBoundary(RunnerMigrationPort $port, LifecycleLockGuard $guard, string $namespace, string $connectionName): ?array
    {
        try {
            $guard->enterMigration($port, $connectionName);

            return $port->migrationBoundary($namespace, $connectionName);
        } catch (\Throwable $error) {
            error_log('migration lock unavailable: ' . $namespace . ' ' . $error->getMessage());

            return null;
        } finally {
            $guard->leaveMigration($port, $connectionName);
        }
    }

    /**
     * @param JournalEntry $entry
     * @return array{0:?string,1:string}
     */
    private function journalMigrationContext(array $entry, ?string $receiptNamespace): array
    {
        $app = $entry['app'];
        $pluginPath = $entry['plugin'] ?? ($app !== '' ? $this->pluginDir . '/' . $app : '');
        $rawManifest = $pluginPath !== '' ? $this->readRawManifest($pluginPath . '/manifest.json') : null;
        $connectionName = is_string($rawManifest['connection'] ?? null) ? $rawManifest['connection'] : 'default';
        if ($receiptNamespace !== null) {
            return [$receiptNamespace, $connectionName];
        }
        if ($app === '' || !is_array($rawManifest) || !is_array($rawManifest['migrations'] ?? null)) {
            return [null, 'default'];
        }

        return [$this->resolveMigrationNamespace($app, $rawManifest), $connectionName];
    }

    private function markPluginBrokenSafely(string $app, string $errorCode, ?LifecycleLease $lease = null): void
    {
        if (!$this->registry instanceof LifecycleRegistry) {
            return;
        }
        $record = $this->registry->pluginRecord($app);
        if ($record === null) {
            return;
        }
        if ($record->state !== PluginState::Broken) {
            $this->registry->transitionState($app, PluginState::Broken, ['last_error_code' => $errorCode], $lease);
        }
    }

    /**
     * 扫无 journal 对应的 backup-<app>-<id> 孤儿目录：插件目录缺失就挪回去，
     * 还在就是已完成操作的残留，直接清掉。
     *
     * @param list<string> $notes
     * @param list<string> $problems
     */
    private function recoverOrphanBackups(array &$notes, array &$problems, bool &$recoveryRequired): void
    {
        $leftovers = glob($this->workDir . '/backup-*');
        if ($leftovers === false) {
            return;
        }
        foreach ($leftovers as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            if (!preg_match('/^backup-(.+)-((?:install|upgrade|uninstall)-[0-9a-f]{12})$/', basename($dir), $match)) {
                continue;
            }
            if (is_file($this->workDir . '/' . $match[2] . '.json')) {
                continue;
            }
            $pluginPath = $this->pluginDir . '/' . $match[1];
            if (is_dir($pluginPath)) {
                try {
                    SafeFs::removeTreeGuarded($dir, [$this->workDir]);
                    $notes[] = '清掉已完成操作的遗留备份 ' . $dir;
                } catch (\Throwable $error) {
                    $recoveryRequired = true;
                    $notes[] = '遗留备份清理失败需人工核查 ' . $dir . '：' . $error->getMessage();
                    $problems[] = 'orphan backup cleanup failed: ' . $dir;
                }
                continue;
            }
            try {
                SafeFs::moveGuarded($dir, $pluginPath, [$this->workDir], [$this->pluginDir]);
                $notes[] = '恢复孤儿备份 ' . $dir . ' 到 ' . $pluginPath;
            } catch (\Throwable $error) {
                $recoveryRequired = true;
                $notes[] = '孤儿备份恢复失败，需人工核查 ' . $dir . '：' . $error->getMessage();
                $problems[] = 'orphan backup restore failed: ' . $dir;
            }
        }
    }

    /**
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, release_id?: ?string, state?: ?string, recovery_required?: bool, migration_committed?: bool, rolled_back?: bool}
     */
    private function applyPackage(
        string $zipFile,
        ?string $sha256,
        ?string $signatureFile,
        bool $allowUnsigned,
        string $kind,
    ): array {
        return $this->guarded(
            fn (LifecycleLockGuard $guard, LifecycleLease $lease): array => $this->applyPackageWithGuard($zipFile, $sha256, $signatureFile, $allowUnsigned, $kind, $guard, $lease),
            fn (string $stage, array $problems, string $code): array => $this->fail(null, null, $stage, $problems, false, $code),
        );
    }

    /**
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, release_id?: ?string, state?: ?string, recovery_required?: bool, migration_committed?: bool, rolled_back?: bool}
     */
    private function applyPackageWithGuard(
        string $zipFile,
        ?string $sha256,
        ?string $signatureFile,
        bool $allowUnsigned,
        string $kind,
        LifecycleLockGuard $guard,
        LifecycleLease $lease,
        ?LifecycleTask $task = null,
    ): array {
        $shaOk = $this->shaMatches($zipFile, $sha256);
        if ($this->isLocked()) {
            return $this->fail(null, null, 'gate', ['编译版或生产宿主不执行插件安装与升级'], $shaOk, ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN);
        }
        try {
            $isolation = $this->isolatePackage($zipFile);
        } catch (\Throwable $error) {
            return $this->fail(null, null, 'isolate', ['操作中断：' . $error->getMessage()], $shaOk);
        }
        try {
            $result = $this->applyIsolated($isolation . '/package.zip', $sha256, $signatureFile, $allowUnsigned, $kind, $shaOk, $guard, $lease, $task);
        } catch (\Throwable $error) {
            $code = $error instanceof LifecycleException ? $error->errorCode : null;
            $result = $this->fail(null, null, 'isolate', ['操作中断：' . $error->getMessage()], $shaOk, $code);
        }
        try {
            SafeFs::removeTreeGuarded($isolation, [$this->workDir]);
        } catch (\Throwable $cleanup) {
            $result['problems'][] = '隔离目录清理失败需人工核查 ' . $isolation . '：' . $cleanup->getMessage();
        }

        return $result;
    }

    /** 包流式拷入本操作独占隔离目录，返回隔离目录绝对路径。 */
    private function isolatePackage(string $zipFile): string
    {
        if (!is_file($zipFile)) {
            throw new \RuntimeException('安装包不存在：' . $zipFile);
        }
        $safe = SafeFs::open($this->workDir);
        $name = 'iso-' . bin2hex(random_bytes(6));
        $safe->makeDir($name, 0700);
        $source = fopen($zipFile, 'rb');
        if ($source === false) {
            throw new \RuntimeException('无法读取安装包：' . $zipFile);
        }
        try {
            $safe->writeStream($name . '/package.zip', $source, 0600);
        } finally {
            fclose($source);
        }

        return $safe->root() . '/' . $name;
    }

    /**
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, release_id?: ?string, state?: ?string, recovery_required?: bool, migration_committed?: bool, rolled_back?: bool}
     */
    private function applyIsolated(
        string $zipFile,
        ?string $sha256,
        ?string $signatureFile,
        bool $allowUnsigned,
        string $kind,
        bool $shaOk,
        LifecycleLockGuard $guard,
        LifecycleLease $lease,
        ?LifecycleTask $task = null,
    ): array {
        // 同一份隔离副本按固定顺序准入：可信预期摘要 → Ed25519 验签 → 标准发行包检查
        if ($sha256 !== null && !$this->shaMatches($zipFile, $sha256)) {
            return $this->fail(null, null, 'sha256', [PackageText::message('supply_sha256_mismatch')], false, ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID);
        }
        $signature = PackageSignature::checkPackage($zipFile, $signatureFile, $this->trustStore->load(), $allowUnsigned);
        if ($signature['problems'] !== []) {
            return $this->fail(null, null, 'signature', $signature['problems'], $shaOk, ErrorCodeRegistry::PLUGIN_SIGNATURE_INVALID);
        }
        $packageDigest = hash_file('sha256', $zipFile);
        $seen = PackageArchive::inspectStandardRelease($zipFile, $sha256);
        if ($seen['manifest'] === null || $seen['payload'] === null || !isset($seen['entries'])) {
            return $this->fail(null, null, 'inspect', $seen['problems'], $shaOk, $seen['error_code'] ?? ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID);
        }
        $manifest = $seen['manifest'];
        $app = $manifest->app;
        $refusal = self::migrationRefusal($manifest);
        if ($refusal !== null) {
            return $this->fail($app, $manifest->version, 'inspect', [$refusal], $shaOk, ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN);
        }
        $pluginPath = $this->pluginDir . '/' . $app;
        $journal = $this->journal($lease);
        $unsettled = $this->unsettled($guard, $app);
        if ($unsettled !== []) {
            return $this->fail($app, $manifest->version, 'journal', $unsettled, $shaOk, ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED);
        }
        $current = $this->registry->installedVersion($app);
        $lifecycleRegistry = $this->registry instanceof LifecycleRegistry ? $this->registry : null;
        $previousRecord = $lifecycleRegistry?->pluginRecord($app);
        $gateCheck = $this->gateProblems($kind, $manifest, $current, $pluginPath, $previousRecord);
        if ($gateCheck['problems'] !== []) {
            return $this->fail($app, $manifest->version, 'gate', $gateCheck['problems'], $shaOk, $gateCheck['error_code']);
        }

        // 保留数据重装：校验既有对象所有权归属当前插件
        $reinstallRetained = $kind === 'install'
            && $previousRecord !== null
            && $previousRecord->state === PluginState::Uninstalled;
        if ($reinstallRetained) {
            foreach ($lifecycleRegistry->ownedObjects($app) as $entry) {
                if ($entry->pluginCode !== $app) {
                    return $this->fail($app, $manifest->version, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION)], $shaOk, ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION);
                }
            }
        }

        // 旧式路由文件不进代次；换目录后中断，旧代次会找不到它而让宿主起不来
        if ($kind === 'upgrade' && is_file($pluginPath . '/config/route.php') && !is_file($pluginPath . '/contract/openapi.yaml')) {
            return $this->fail($app, $manifest->version, 'gate', [PackageText::message('executor_legacy_route_upgrade', ['app' => $app])], $shaOk, ErrorCodeRegistry::ASSEMBLY_MISMATCH);
        }
        try {
            $this->assemblyPort->sealCurrent($this->repoRoot);
        } catch (LifecycleException $error) {
            return $this->fail($app, $manifest->version, $error->stage, $error->problems, $shaOk, $error->errorCode);
        }

        try {
            $snapshot = $this->registry->snapshot($app);
            $id = $journal->begin($kind, $app, 'keep', $pluginPath, $snapshot);
            $journal->bindRequest($id, $task?->publicId, $lease->fenceToken);
        } catch (\Throwable $error) {
            return $this->fail($app, $manifest->version, 'journal', ['操作中断：' . $error->getMessage()], $shaOk);
        }

        $staged = $this->workDir . '/staged-' . $id;
        $backup = $this->workDir . '/backup-' . $app . '-' . $id;
        $previousRelease = $this->assemblyPort->currentReleaseId();
        $migrationCommitted = false;
        $migrationDirty = false;
        $committed = false;
        $stage = 'extract';
        $pending = [];
        try {
            $guard->assertLeaseValid();
            $this->ensurePluginDir();
            PackageArchive::unpack($zipFile, $seen['payload'], $staged, $manifest, [], $seen['entries']);
            $journal->setPaths($id, staged: $staged);
            $journal->recordFileStep($id, 'stage', $staged, 'committed');
            $journal->mark($id, 'staged');

            $rawManifest = $this->readRawManifest($staged . '/manifest.json');
            $manifestDigest = hash_file('sha256', $staged . '/manifest.json');
            if (!is_string($manifestDigest) || preg_match('/^[a-f0-9]{64}$/', $manifestDigest) !== 1) {
                throw new LifecycleException(ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID, 'gate', ['cannot calculate real manifest_sha256']);
            }
            // 写过渡态：升级时不提前覆盖 version，保留 resume_state
            if ($kind === 'upgrade') {
                // 先落盘再写账本：两步之间中断时，恢复凭它认出 upgrading 是本次写入的
                $journal->mark($id, 'upgrade_prepared');
            }
            if ($lifecycleRegistry !== null) {
                if ($kind === 'install') {
                    $this->transition($journal, $id, $guard, $app, PluginState::Installing, [
                        'name' => $app,
                        'version' => $manifest->version,
                        'desired_state' => PluginState::Disabled,
                        'manifest_sha256' => $manifestDigest,
                        'package_sha256' => is_string($packageDigest) ? $packageDigest : null,
                        'publisher_key_id' => $signature['kid'],
                        'database_requirements' => is_array($rawManifest['database_requirements'] ?? null) ? $rawManifest['database_requirements'] : [],
                        'migration_namespace' => $this->resolveMigrationNamespace($app, $rawManifest),
                        'last_request_id' => $task?->id,
                        'last_error_code' => null,
                    ]);
                } else {
                    $resume = $previousRecord !== null && $previousRecord->state === PluginState::Enabled
                        ? PluginState::Enabled
                        : PluginState::Disabled;
                    $this->transition($journal, $id, $guard, $app, PluginState::Upgrading, [
                        'resume_state' => $resume,
                        'last_request_id' => $task?->id,
                        'last_error_code' => null,
                    ]);
                }
            } elseif ($kind === 'upgrade' && $snapshot !== null) {
                $this->registry->beginUpgrade($app, $snapshot);
                $this->recordSnapshotVersion($journal, $id, $app);
            }

            $stage = 'place';
            if ($kind === 'upgrade' && is_dir($pluginPath)) {
                $journal->setPaths($id, backup: $backup);
                SafeFs::moveGuarded($pluginPath, $backup, [$this->pluginDir], [$this->workDir]);
                $journal->recordFileStep($id, 'backup', $backup, 'committed');
                $journal->mark($id, 'backup');
            }
            SafeFs::moveGuarded($staged, $pluginPath, [$this->workDir], [$this->pluginDir]);
            $digest = hash_file('sha256', $pluginPath . '/manifest.json');
            if (!is_string($digest) || preg_match('/^[a-f0-9]{64}$/', $digest) !== 1) {
                throw new LifecycleException(ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID, 'place', ['cannot calculate real manifest_sha256']);
            }
            $journal->recordFileStep($id, 'place', $pluginPath, 'committed', $digest);
            $journal->mark($id, 'placed');

            // L3 目标库迁移锁 -> 多命名空间迁移 -> 登记对象所有权 -> 释放 L3
            $migrationPort = $this->migrationPort;
            if ($migrationPort !== null) {
                $stage = 'migrate';
                $namespace = $this->resolveMigrationNamespace($app, $rawManifest);
                $connectionName = is_string($rawManifest['connection'] ?? null) ? $rawManifest['connection'] : 'default';
                $guard->enterMigration($migrationPort, $connectionName);
                try {
                    if ($migrationPort instanceof RunnerMigrationPort) {
                        $journal->recordBoundary($id, $migrationPort->migrationBoundary($namespace, $connectionName));
                    }
                    $journal->mark($id, 'migrating');
                    $migReceipt = $migrationPort->migrate($app, $namespace, $pluginPath, $this->databaseFacts->driver ?? '', [
                        'kind' => $kind,
                        'reinstall' => $reinstallRetained,
                        'request_id' => $task?->id,
                        'connection' => $connectionName,
                    ]);
                    // 回执落盘可能失败；先在内存固定迁移结局，异常路径不得按未迁移回滚。
                    $migrationCommitted = $migReceipt->appliedVersions !== [];
                    $migrationDirty = $migReceipt->unconfirmedResidue;
                    $journal->recordMigration($id, $migReceipt);
                    if (!$migReceipt->succeeded) {
                        // 回执带未确认残留时，journal 已自动登记，恢复不会再动现场
                        throw new LifecycleException(
                            $migReceipt->errorCode ?? ($migrationDirty ? ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED : ErrorCodeRegistry::INTERNAL_ERROR),
                            'migrate',
                            $migReceipt->detail !== null ? [$migReceipt->detail] : [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED)],
                            $migrationDirty,
                        );
                    }
                    if ($lifecycleRegistry !== null) {
                        if ($migReceipt->ownedObjects !== []) {
                            $lifecycleRegistry->recordOwnership($app, $migReceipt->ownedObjects, $guard->currentLease());
                        }
                        if ($reinstallRetained) {
                            $lifecycleRegistry->markObjectsState($app, OwnershipRecord::STATE_ACTIVE, $guard->currentLease());
                        }
                    }
                    if ($task !== null && $this->queue !== null) {
                        $this->queue->updateProgress($task->publicId, $lease->fenceToken, [
                            'stage' => 'migrated',
                            'progress' => 60,
                            'migration_batch_id' => $migReceipt->batchId,
                        ]);
                    }
                } finally {
                    $guard->leaveMigration($migrationPort, $connectionName);
                }
            } elseif ($reinstallRetained) {
                $lifecycleRegistry->markObjectsState($app, OwnershipRecord::STATE_ACTIVE, $guard->currentLease());
            }

            // L4 装配与受控发布（严禁持有 L3 迁移锁进入 L4；激活前强制复核 L2 租约）
            $stage = 'collect';
            $activatedReleaseId = $this->publish($journal, $id, $guard, $previousRelease, $pending);

            // 终态落库前再次复核 L2 租约，防脑裂写成功态
            $stage = 'register';
            $guard->assertLeaseValid();
            if ($lifecycleRegistry !== null) {
                $targetState = $kind === 'upgrade'
                    ? ($previousRecord !== null && $previousRecord->state === PluginState::Enabled ? PluginState::Enabled : PluginState::Disabled)
                    : PluginState::Disabled;
                $this->transition($journal, $id, $guard, $app, $targetState, [
                    'name' => $app,
                    'version' => $manifest->version,
                    'resume_state' => null,
                    'desired_state' => $targetState,
                    'active_release_id' => $activatedReleaseId,
                    'pending_release_id' => null,
                    'manifest_sha256' => $digest,
                    'package_sha256' => is_string($packageDigest) ? $packageDigest : null,
                    'publisher_key_id' => $signature['kid'],
                    'residue' => null,
                    'last_error_code' => null,
                ]);
            } else {
                $this->registry->recordInstall($app, $app, $manifest->version, $digest);
                $this->recordSnapshotVersion($journal, $id, $app);
                if ($kind === 'upgrade' && $snapshot !== null) {
                    $this->registry->finishUpgrade($app, $snapshot, $manifest->version, $digest);
                    $this->recordSnapshotVersion($journal, $id, $app);
                }
            }
            $journal->markRegistered($id, $digest);
            // 提交决定落盘后只向前清备份，中断恢复不得再回滚
            $journal->mark($id, 'committed');
            $committed = true;
            $stage = 'cleanup';
            $this->markCommitted($task, $lease);
            if (is_dir($backup)) {
                SafeFs::removeTreeGuarded($backup, [$this->workDir]);
            }
            if (!$journal->finish($id)) {
                throw new \RuntimeException(PackageText::message('journal_not_closed'));
            }

            $result = $this->report('ok', $app, $manifest->version, 'done', [], $shaOk, $signature['verified'], false);
            $result['release_id'] = $activatedReleaseId;
            $result['state'] = $this->registry->snapshot($app)?->desiredState;
            $result['recovery_required'] = false;

            return $result;
        } catch (\Throwable $error) {
            $problems = array_merge($pending, ['操作中断：' . $error->getMessage()]);
            $errorCode = $error instanceof LifecycleException ? $error->errorCode : null;
            $leaseLost = $errorCode === ErrorCodeRegistry::LIFECYCLE_LEASE_LOST || !$this->leasePort->verify($lease);
            if ($kind === 'upgrade' && $stage === 'extract'
                && ($error instanceof PluginRegistryConflictException || $errorCode === ErrorCodeRegistry::STALE_VERSION)) {
                // 条件更新没有命中：账本不是本操作改的，回滚不得拿旧快照覆盖
                try {
                    $journal->mark($id, 'upgrade_unclaimed');
                } catch (\Throwable $markError) {
                    $problems[] = $markError->getMessage();
                }
            }
            if (!$committed && ($migrationCommitted || $migrationDirty)) {
                // 库结构已经前进或结果不明：保留现场、备份与 journal 等权威核对，绝不恢复成可执行的旧态
                if (!$leaseLost) {
                    $this->markPluginBrokenSafely($app, ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $lease);
                }
                try {
                    $journal->markUnconfirmed($id, 'migration-committed-terminal-incomplete:' . $app);
                } catch (\Throwable $journalError) {
                    // migrating 步骤已先落盘，恢复仍会按结果不明处理
                    $problems[] = $journalError->getMessage();
                }
            } elseif (!$committed && !$leaseLost) {
                $problems = array_merge($problems, $this->rollBack($id, $lease, $previousRelease));
            }
            // 失租后不再回写任何共享状态，journal 留给持新 fence 的执行器收口
            $unsettled = $journal->isPending($id);
            if ($unsettled) {
                $problems[] = PackageText::message('journal_retained', ['id' => $id]);
            }
            $failed = $this->fail($app, $manifest->version, $stage, array_values(array_unique($problems)), $shaOk, match (true) {
                $leaseLost => ErrorCodeRegistry::LIFECYCLE_LEASE_LOST,
                $unsettled => ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED,
                default => $errorCode,
            });
            $failed['recovery_required'] = $unsettled;
            $failed['migration_committed'] = $migrationCommitted;
            $failed['rolled_back'] = !$unsettled;

            return $failed;
        }
    }

    private function ensurePluginDir(): void
    {
        if (is_dir($this->pluginDir)) {
            return;
        }
        if (!mkdir($this->pluginDir, 0755, true) && !is_dir($this->pluginDir)) {
            throw new \RuntimeException('无法创建插件目录：' . $this->pluginDir);
        }
        chmod($this->pluginDir, 0755);
    }

    /**
     * @return array{problems: list<string>, error_code: ?string}
     */
    private function gateProblems(
        string $kind,
        PluginPackageManifest $manifest,
        ?string $current,
        string $pluginPath,
        ?PluginRecord $previousRecord,
    ): array {
        $problems = [];
        $errorCode = null;
        $app = $manifest->app;
        if ($previousRecord?->state === PluginState::Broken) {
            return ['problems' => [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_BROKEN)], 'error_code' => ErrorCodeRegistry::PLUGIN_BROKEN];
        }
        if ($kind === 'upgrade' && $current !== null
            && !in_array($this->registry->snapshot($app)?->state, ['enabled', 'installed', 'disabled'], true)) {
            return ['problems' => [PackageText::message('registry_restore_conflict', ['app' => $app])], 'error_code' => ErrorCodeRegistry::PLUGIN_STATE_INVALID];
        }
        if ($kind === 'install') {
            if ($current !== null) {
                $problems[] = '插件已安装：' . $app . ' ' . $current;
                $errorCode = ErrorCodeRegistry::PLUGIN_ALREADY_INSTALLED;
            }
            if (is_dir($pluginPath)) {
                $problems[] = '插件目录已存在，不静默覆盖：' . $pluginPath;
                $errorCode ??= ErrorCodeRegistry::PLUGIN_ALREADY_INSTALLED;
            }
        } else {
            if ($current === null) {
                $problems[] = '插件未安装，无法升级：' . $app;
                $errorCode = ErrorCodeRegistry::PLUGIN_NOT_INSTALLED;
            } elseif ($kind === 'upgrade' && $current === $manifest->version) {
                $problems[] = '目标版本与已装版本相同，不算升级：' . $current;
                $errorCode = ErrorCodeRegistry::PLUGIN_DOWNGRADE_FORBIDDEN;
            }
            if ($current !== null && !is_dir($pluginPath)) {
                $problems[] = '插件有安装记录但运行目录缺失：' . $pluginPath;
                $errorCode ??= ErrorCodeRegistry::PLUGIN_FILES_MISSING;
            }
        }
        $installedVersions = $this->registry->installedVersions();
        $installedRequires = [];
        if ($kind === 'upgrade' && $current !== null) {
            $loadedRequires = PluginInstalledManifests::requires($this->pluginDir, $installedVersions);
            if ($loadedRequires === null) {
                $problems[] = PackageText::message('installed_requires_unavailable');
                $errorCode ??= ErrorCodeRegistry::PLUGIN_FILES_MISSING;
            } else {
                $installedRequires = $loadedRequires;
            }
        }
        if ($this->databaseFacts === null) {
            $problems[] = PackageText::message('db_facts_unavailable');
            $errorCode ??= ErrorCodeRegistry::PLUGIN_DB_INCOMPATIBLE;
        } else {
            $compatibility = PluginCompatibility::evaluate(
                $manifest,
                $this->databaseFacts->driver,
                $this->databaseFacts->serverVersion,
                $this->databaseFacts->extensions,
                $installedVersions,
                $this->registry->occupiedApps(),
                $kind === 'enable' ? null : $current,
                $installedRequires,
            );
            $problems = array_merge($problems, $compatibility['problems']);
            $errorCode ??= $compatibility['error_code'];
        }

        return ['problems' => array_values(array_unique($problems)), 'error_code' => $errorCode];
    }

    /** @return list<string> 清单声明依赖 $app 且已启用的其他插件 */
    private function dependentsOf(string $app): array
    {
        if (!$this->registry instanceof LifecycleRegistry) {
            return [];
        }
        $dependents = [];
        foreach ($this->registry->allRecords() as $record) {
            if ($record->code === $app) {
                continue;
            }
            if (!$record->isExecutable()) {
                continue;
            }
            $manifestFile = $this->pluginDir . '/' . $record->code . '/manifest.json';
            if (!is_file($manifestFile)) {
                continue;
            }
            $raw = file_get_contents($manifestFile);
            if (!is_string($raw)) {
                continue;
            }
            $parsed = PluginPackageManifest::parse($raw);
            if ($parsed['manifest'] !== null && array_key_exists($app, $parsed['manifest']->requires)) {
                $dependents[] = $record->code;
            }
        }

        return $dependents;
    }

    /** @return array<string, mixed> */
    private function readRawManifest(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $raw = file_get_contents($file);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $k => $v) {
            $out[(string) $k] = $v;
        }

        return $out;
    }

    /** @param array<string, mixed> $rawManifest */
    private function resolveMigrationNamespace(string $app, array $rawManifest): string
    {
        $migrations = $rawManifest['migrations'] ?? null;
        if (is_array($migrations) && is_string($migrations['namespace'] ?? null) && $migrations['namespace'] !== '') {
            return $migrations['namespace'];
        }

        return $app;
    }

    /** 生命周期闸只看构建清单：development 之外的缺失、坏 JSON 与取值都按编译制品拒绝。 */
    private function isLocked(): bool
    {
        return BuildKind::compiledForFile($this->buildManifest);
    }

    private function shaMatches(string $zipFile, ?string $sha256): bool
    {
        if ($sha256 === null || !is_file($zipFile)) {
            return false;
        }
        $digest = hash_file('sha256', $zipFile);

        return is_string($digest) && hash_equals(strtolower($sha256), $digest);
    }

    private function journal(?LifecycleLease $lease = null, ?\Closure $collectContracts = null): PackageJournal
    {
        return new PackageJournal($this->workDir, $this->pluginDir, $this->registry, $collectContracts, $lease);
    }

    /**
     * @param list<string> $problems
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string}
     */
    private function report(string $result, ?string $app, ?string $version, string $stage, array $problems, bool $shaOk, bool $sigOk, bool $dataRemoved, ?string $errorCode = null): array
    {
        return [
            'result' => $result,
            'app' => $app,
            'version' => $version,
            'stage' => $stage,
            'problems' => $problems,
            'sha256_verified' => $shaOk,
            'signature_verified' => $sigOk,
            'data_removed' => $dataRemoved,
            'error_code' => $errorCode,
        ];
    }

    /**
     * @param list<string> $problems
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string}
     */
    private function fail(?string $app, ?string $version, string $stage, array $problems, bool $shaOk, ?string $errorCode = null): array
    {
        return $this->report('failed', $app, $version, $stage, $problems, false, false, false, $errorCode);
    }

    /**
     * @return array{result: string, app: string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, state: ?string}
     */
    private function okState(string $app, ?string $version, string $state): array
    {
        return [
            'result' => 'ok',
            'app' => $app,
            'version' => $version,
            'stage' => 'done',
            'problems' => [],
            'sha256_verified' => false,
            'signature_verified' => false,
            'data_removed' => false,
            'error_code' => null,
            'state' => $state,
        ];
    }

    /**
     * @param list<string> $problems
     * @return array{result: string, app: string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, state: ?string}
     */
    private function failState(string $app, ?string $version, string $stage, array $problems, string $errorCode): array
    {
        return [
            'result' => 'failed',
            'app' => $app,
            'version' => $version,
            'stage' => $stage,
            'problems' => $problems,
            'sha256_verified' => false,
            'signature_verified' => false,
            'data_removed' => false,
            'error_code' => $errorCode,
            'state' => null,
        ];
    }
}
