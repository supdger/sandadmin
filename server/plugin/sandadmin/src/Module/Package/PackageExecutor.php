<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Contract\KernelApi\KernelApiVersion;
use Sandadmin\Infra\BuildKind;
use Sandadmin\Infra\File\SafeFs;
use Sandadmin\Infra\Migration\ManualRecoveryPoint;

/**
 * 插件生命周期唯一执行器与恢复系统（N07 核心）：
 * - 统一承接安装、升级、启用、停用、卸载、保留数据重装、恢复与离线受控清理；
 * - 网页通道与 CLI 通道共用统一申请队列，由本执行器串行认领；
 * - 严格按冻结加锁顺序（L2 生命周期租约 -> L3 目标库迁移锁 -> 释放 L3 -> L4 装配发布切换 -> 复核 L2 -> 释放 L2）执行；
 * - 卸载永远保留业务数据表（D03 红线），未确认残留绝不得报告为成功。
 */
final class PackageExecutor
{
    private const DATA_POLICIES = ['keep', 'export-delete', 'delete'];

    private readonly PackageTrustStore $trustStore;

    private readonly LifecycleLeasePort $leasePort;

    private readonly AssemblyPort $assemblyPort;

    private readonly PackageCompatGate $compatGate;

    /** @var list<string> 最近一次执行的锁轨迹（供测试验证冻结加锁顺序） */
    private array $lockTrace = [];

    public function __construct(
        private readonly PluginRegistry $registry,
        private readonly string $repoRoot,
        private readonly string $pluginDir,
        private readonly string $workDir,
        private readonly string $dbDriver,
        private readonly string $buildManifest,
        ?PackageTrustStore $trustStore = null,
        private readonly ?LifecycleQueue $queue = null,
        ?LifecycleLeasePort $leasePort = null,
        private readonly ?MigrationPort $migrationPort = null,
        ?AssemblyPort $assemblyPort = null,
        ?PackageCompatGate $compatGate = null,
        private readonly string $executorId = 'package-ops',
        private readonly ?LifecycleAuthorization $authorization = null,
    ) {
        if ($registry instanceof DbalPluginRegistry
            && ($leasePort === null || $migrationPort === null || $assemblyPort === null)) {
            throw new \InvalidArgumentException('real database lifecycle execution requires explicit lease, migration, and persistent assembly ports');
        }
        $this->trustStore = $trustStore ?? PackageTrustStore::forRepo($repoRoot, $buildManifest);
        $this->leasePort = $leasePort ?? new MemoryLeasePort();
        $this->assemblyPort = $assemblyPort ?? new ContractAssemblyPort();
        $this->compatGate = $compatGate ?? new PackageCompatGate($dbDriver);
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
     * 启用插件（disabled -> enabled）：校验文件、依赖、状态机并事务递增 state_version。
     *
     * @return array{result: string, app: string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, state: ?string}
     */
    public function enable(string $app): array
    {
        if (!$this->registry instanceof LifecycleRegistry) {
            $ver = $this->registry->installedVersion($app);
            if ($ver === null) {
                return $this->failState($app, null, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_NOT_INSTALLED)], ErrorCodeRegistry::PLUGIN_NOT_INSTALLED);
            }

            return $this->okState($app, $ver, PluginState::Enabled->value);
        }

        $guard = new LifecycleLockGuard($this->leasePort);
        try {
            $guard->acquireLease();

            return $this->enableWithinLease($app, $guard);
        } catch (LifecycleException $error) {
            return $this->failState($app, null, $error->stage, $error->problems !== [] ? $error->problems : [$error->getMessage()], $error->errorCode);
        } finally {
            $guard->releaseLease();
            $this->lockTrace = $guard->trace();
        }
    }

    /**
     * 停用插件（enabled -> disabled）：校验反向依赖，事务提交后 0 延迟撤销执行资格。
     *
     * @return array{result: string, app: string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, state: ?string}
     */
    public function disable(string $app): array
    {
        if (!$this->registry instanceof LifecycleRegistry) {
            return $this->failState($app, null, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN)], ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN);
        }

        $guard = new LifecycleLockGuard($this->leasePort);
        try {
            $guard->acquireLease();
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
            $blockedBy = $this->enabledDependentsOf($app);
            if ($blockedBy !== []) {
                return $this->failState(
                    $app,
                    $record->version,
                    'gate',
                    [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_DEPENDENCY_BLOCKED) . ': ' . implode(',', $blockedBy)],
                    ErrorCodeRegistry::PLUGIN_DEPENDENCY_BLOCKED,
                );
            }
            $guard->assertLeaseValid();
            $next = $this->registry->transitionState($app, PluginState::Disabled, [
                'desired_state' => PluginState::Disabled,
                'last_error_code' => null,
            ], $guard->currentLease());

            return $this->okState($app, $next->version, $next->state->value);
        } catch (LifecycleException $error) {
            return $this->failState($app, null, $error->stage, $error->problems !== [] ? $error->problems : [$error->getMessage()], $error->errorCode);
        } finally {
            $guard->releaseLease();
            $this->lockTrace = $guard->trace();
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

        $guard = new LifecycleLockGuard($this->leasePort);
        try {
            $lease = $guard->acquireLease();
        } catch (LifecycleException $error) {
            $this->lockTrace = $guard->trace();

            return $this->fail($app, null, $error->stage, $error->problems !== [] ? $error->problems : [$error->getMessage()], false, $error->errorCode);
        }

        try {
            return $this->runUninstall($app, $guard, $lease);
        } finally {
            $guard->releaseLease();
            $this->lockTrace = $guard->trace();
        }
    }

    /**
     * 离线受控清理编排（P0-08 全部 10 条硬条件）：
     * 仅限离线维护通道；先逐对象物理删除并核验，全部确认后再归档清理登记，绝不先删账本。
     *
     * @return array{result: string, app: string, version: ?string, stage: string, problems: list<string>, purged_objects: list<string>, error_code: ?string, recovery_required: bool}
     */
    public function purgeOffline(string $app, PurgeApproval $approval): array
    {
        if ($this->isLocked()) {
            return $this->purgeFail($app, null, 'gate', ['compiled or production hosts must not enable table purge entry'], ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN);
        }
        $migrationPort = $this->migrationPort;
        if (!$this->registry instanceof LifecycleRegistry || $migrationPort === null) {
            return [
                'result' => 'failed',
                'app' => $app,
                'version' => null,
                'stage' => 'gate',
                'problems' => [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN)],
                'purged_objects' => [],
                'error_code' => ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN,
                'recovery_required' => false,
            ];
        }

        $guard = new LifecycleLockGuard($this->leasePort);
        try {
            $lease = $guard->acquireLease();
            $record = $this->registry->pluginRecord($app);
            // 1. 状态必须为 uninstalled
            if ($record === null || $record->state !== PluginState::Uninstalled) {
                return $this->purgeFail($app, $record?->version, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_STATE_INVALID)], ErrorCodeRegistry::PLUGIN_STATE_INVALID);
            }
            // 2/5/8/9/10. 审批要素核验
            $configuredRecoveryRef = null;
            if ($migrationPort instanceof RunnerMigrationPort) {
                try {
                    $configuredRecoveryRef = $migrationPort->recoveryPointReference();
                } catch (\Throwable) {
                    $configuredRecoveryRef = null;
                }
            }
            $activeRequests = $this->queue !== null ? $this->queue->listActive() : [];
            // 权威核验：队列账本必须已经排空；恢复点必须格式合法且与迁移执行器实际装配一致；
            // 审批必须显式绑定登记账本里的 manifest 摘要。调用方自报的布尔证明不再作为依据。
            if (
                $activeRequests !== []
                || !ManualRecoveryPoint::validReference(trim($approval->recoveryPointRef))
                || ($configuredRecoveryRef !== null && !hash_equals($configuredRecoveryRef, trim($approval->recoveryPointRef)))
                || !ManualRecoveryPoint::validReference(trim($approval->approvalRef))
                || trim($approval->actorRef) === ''
                || $approval->confirmApp !== $app
                || preg_match('/^[a-f0-9]{64}$/', $record->manifestSha256) !== 1
                || !is_string($approval->manifestSha256)
                || !hash_equals($record->manifestSha256, strtolower(trim($approval->manifestSha256)))
            ) {
                return $this->purgeFail($app, $record->version, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_PURGE_FORBIDDEN)], ErrorCodeRegistry::PLUGIN_PURGE_FORBIDDEN);
            }
            // 3. 无任何已安装形态（含停用）插件依赖本插件；不能只查 enabled
            $dependents = $this->installedDependentsOf($app);
            if ($dependents !== []) {
                return $this->purgeFail($app, $record->version, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_DEPENDENCY_BLOCKED)], ErrorCodeRegistry::PLUGIN_DEPENDENCY_BLOCKED);
            }
            // 4. 所有权登记完整且全部归属本插件（严禁按前缀推导删表）
            $owned = $this->registry->ownedObjects($app);
            if ($owned === []) {
                return $this->purgeFail($app, $record->version, 'ownership', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION)], ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION);
            }
            $expectedNames = [];
            foreach ($owned as $entry) {
                if ($entry->pluginCode !== $app
                    || $entry->databaseIdentity !== $approval->databaseIdentity
                    || !$this->ownershipEntryShapeValid($entry)) {
                    return $this->purgeFail($app, $record->version, 'ownership', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION)], ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION);
                }
                if ($entry->ownershipState !== OwnershipRecord::STATE_PURGED) {
                    $expectedNames[] = $entry->objectName;
                }
            }
            $sortedExpected = $expectedNames;
            $sortedConfirmed = $approval->confirmedObjects;
            sort($sortedExpected);
            sort($sortedConfirmed);
            if ($sortedExpected === [] || $sortedExpected !== $sortedConfirmed) {
                return $this->purgeFail($app, $record->version, 'ownership', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION)], ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION);
            }

            // 7. 在 L3 迁移锁内现场复核并逐对象物理删除
            $purged = [];
            $journal = $this->journal();
            $journalId = $journal->begin('purge_offline', $app, 'purge', $this->pluginDir . '/' . $app);
            $journal->bindRequest($journalId, null, $lease->fenceToken);
            $connectionName = $owned[0]->connectionName;
            try {
                $guard->enterMigration($migrationPort, $connectionName);
                $verify = $migrationPort->verifyOwnership($app, $approval->databaseIdentity, $owned);
                if (!$verify['verified'] || $verify['unconfirmed']) {
                    $journal->markUnconfirmed($journalId, 'purge-verify-failed:' . $app);
                    $this->registry->transitionState($app, PluginState::Broken, [
                        'last_error_code' => ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED,
                    ], $guard->currentLease());

                    return $this->purgeFail($app, $record->version, 'verify', $verify['problems'] !== [] ? $verify['problems'] : [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED)], ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, true);
                }
                foreach ($owned as $entry) {
                    if ($entry->ownershipState === OwnershipRecord::STATE_PURGED) {
                        continue;
                    }
                    $guard->assertLeaseValid();
                    $dropped = $migrationPort->dropOwnedObject($entry);
                    if (!$dropped) {
                        $journal->markUnconfirmed($journalId, 'drop-failed:' . $entry->objectName);
                        $this->registry->transitionState($app, PluginState::Broken, [
                            'last_error_code' => ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED,
                        ], $guard->currentLease());

                        return [
                            'result' => 'failed',
                            'app' => $app,
                            'version' => $record->version,
                            'stage' => 'purge',
                            'problems' => [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED) . ': ' . $entry->objectName],
                            'purged_objects' => $purged,
                            'error_code' => ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED,
                            'recovery_required' => true,
                        ];
                    }
                    // 删除进度逐对象立即持久化；中途失败时后续恢复能精确知道哪些对象已确认删除。
                    $this->registry->recordOwnership($app, [$entry->withState(OwnershipRecord::STATE_PURGED)], $guard->currentLease());
                    $purged[] = $entry->objectName;
                    $journal->mark($journalId, 'dropped:' . $entry->objectName);
                }
            } catch (\Throwable $error) {
                $journal->markUnconfirmed($journalId, 'purge-error:' . $error->getMessage());
                $leaseLost = $error instanceof LifecycleException && $error->errorCode === ErrorCodeRegistry::LIFECYCLE_LEASE_LOST;
                if (!$leaseLost) {
                    $this->registry->transitionState($app, PluginState::Broken, [
                        'last_error_code' => ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED,
                    ], $guard->currentLease());
                }
                $code = $leaseLost ? ErrorCodeRegistry::LIFECYCLE_LEASE_LOST : ($error instanceof LifecycleException ? $error->errorCode : ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED);

                return [
                    'result' => 'failed',
                    'app' => $app,
                    'version' => $record->version,
                    'stage' => 'purge',
                    'problems' => [$error->getMessage()],
                    'purged_objects' => $purged,
                    'error_code' => $code,
                    'recovery_required' => true,
                ];
            } finally {
                $guard->leaveMigration($migrationPort, $connectionName);
            }

            $guard->assertLeaseValid();
            $this->registry->purgePlugin($app, $guard->currentLease());
            $journal->finish($journalId);

            return [
                'result' => 'ok',
                'app' => $app,
                'version' => $record->version,
                'stage' => 'done',
                'problems' => [],
                'purged_objects' => $purged,
                'error_code' => null,
                'recovery_required' => false,
            ];
        } catch (LifecycleException $error) {
            return $this->purgeFail($app, null, $error->stage, $error->problems !== [] ? $error->problems : [$error->getMessage()], $error->errorCode, $error->recoveryRequired);
        } finally {
            $guard->releaseLease();
            $this->lockTrace = $guard->trace();
        }
    }

    /**
     * 串行认领统一申请队列中的待执行申请并执行，同步回写阶段、回执、错误码与终态。
     *
     * @return array{claimed: bool, task: ?LifecycleTask, result: ?array<string, mixed>}
     */
    public function claimAndExecute(?string $publicId = null): array
    {
        if ($this->queue === null) {
            return ['claimed' => false, 'task' => null, 'result' => null];
        }
        $guard = new LifecycleLockGuard($this->leasePort);
        try {
            $lease = $guard->acquireLease();
        } catch (LifecycleException $error) {
            $this->lockTrace = $guard->trace();

            return [
                'claimed' => false,
                'task' => null,
                'result' => $this->fail(null, null, $error->stage, $error->problems !== [] ? $error->problems : [$error->getMessage()], false, $error->errorCode),
            ];
        }

        $task = null;
        try {
            $task = $this->queue->claim($this->executorId, $lease->fenceToken, $publicId);
            if ($task === null) {
                return ['claimed' => false, 'task' => null, 'result' => null];
            }
            $this->queue->updateProgress($task->publicId, $lease->fenceToken, [
                'stage' => 'running',
                'progress' => 15,
            ]);
            $result = $this->dispatchTask($task, $guard, $lease);
            $guard->assertLeaseValid();

            $succeeded = ($result['result'] ?? 'failed') === 'ok';
            $recoveryRequired = ($result['recovery_required'] ?? false) === true;
            $finishedTask = $this->queue->finish(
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
                    $task = $this->queue->finish($task->publicId, $lease->fenceToken, $leaseLost ? LifecycleTask::STATE_RECOVERING : LifecycleTask::STATE_FAILED, [
                        'stage' => $error->stage,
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
        } finally {
            $guard->releaseLease();
            $this->lockTrace = $guard->trace();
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
        $guard = new LifecycleLockGuard($this->leasePort);
        try {
            $lease = $guard->acquireLease();
        } catch (LifecycleException $error) {
            $this->lockTrace = $guard->trace();

            return [
                'result' => 'failed',
                'app' => null,
                'version' => null,
                'stage' => 'recover',
                'problems' => $error->problems !== [] ? $error->problems : [$error->getMessage()],
                'notes' => [],
                'sha256_verified' => false,
                'signature_verified' => false,
                'data_removed' => false,
                'error_code' => $error->errorCode,
                'recovery_required' => true,
            ];
        }

        try {
            return $this->runRecover($guard, $lease);
        } finally {
            $guard->releaseLease();
            $this->lockTrace = $guard->trace();
        }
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
        if ($activeRelease !== null && $record->activeReleaseId !== null && $record->activeReleaseId !== $activeRelease) {
            return PluginRuntimeState::AssemblyMismatch;
        }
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
        foreach ([$sha, $task->packageSha256, is_string($task->payload['package_sha256'] ?? null) ? $task->payload['package_sha256'] : null] as $expected) {
            if (is_string($expected) && $expected !== '' && !hash_equals(strtolower($expected), $actualDigest)) {
                return $this->fail($task->targetCode, $task->toVersion, 'claim', ['registered package digest does not match actual file'], false, ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID);
            }
        }
        $inspection = PackageArchive::inspect($zip, $actualDigest);
        if ($inspection['manifest'] === null || $inspection['problems'] !== []) {
            return $this->fail($task->targetCode, $task->toVersion, 'claim', $inspection['problems'], true, $inspection['error_code'] ?? ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID);
        }
        $manifest = $inspection['manifest'];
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
        if ($signature === null) {
            return $allowUnsigned;
        }
        if (!is_string($signature) || !is_file($signature)) {
            return false;
        }
        $raw = file_get_contents($signature);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return false;
        }
        $kid = is_string($decoded['kid'] ?? null) ? $decoded['kid'] : null;

        return $kid !== null
            && (!is_string($task->signatureKeyId) || $task->signatureKeyId === '' || $task->signatureKeyId === $kid);
    }

    /**
     * @return array{result: string, app: string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, state: ?string}
     */
    private function enableWithinLease(string $app, LifecycleLockGuard $guard): array
    {
        if (!$this->registry instanceof LifecycleRegistry) {
            return $this->failState($app, null, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN)], ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN);
        }
        $record = $this->registry->pluginRecord($app);
        if ($record === null || $record->state === PluginState::Uninstalled) {
            return $this->failState($app, null, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_NOT_INSTALLED)], ErrorCodeRegistry::PLUGIN_NOT_INSTALLED);
        }
        if ($record->state === PluginState::Enabled) {
            return $this->failState($app, $record->version, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_ALREADY_ENABLED)], ErrorCodeRegistry::PLUGIN_ALREADY_ENABLED);
        }
        if ($record->state !== PluginState::Disabled) {
            return $this->failState($app, $record->version, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_STATE_INVALID)], ErrorCodeRegistry::PLUGIN_STATE_INVALID);
        }
        if (!is_dir($this->pluginDir . '/' . $app) || !is_file($this->pluginDir . '/' . $app . '/manifest.json')) {
            return $this->failState($app, $record->version, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_FILES_MISSING)], ErrorCodeRegistry::PLUGIN_FILES_MISSING);
        }
        $rawManifest = file_get_contents($this->pluginDir . '/' . $app . '/manifest.json');
        $decodedManifest = $this->readRawManifest($this->pluginDir . '/' . $app . '/manifest.json');
        $parsed = is_string($rawManifest) ? PluginPackageManifest::parse($rawManifest) : ['manifest' => null, 'problems' => ['plugin manifest is unreadable']];
        if ($decodedManifest === [] || $parsed['manifest'] === null) {
            return $this->failState($app, $record->version, 'gate', $parsed['problems'] !== [] ? $parsed['problems'] : ['plugin manifest is invalid'], ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID);
        }
        $compat = $this->compatGate->check($parsed['manifest'], $decodedManifest, $this->registry->allRecords(), $this->registry);
        if (!$compat['ok']) {
            return $this->failState($app, $record->version, 'gate', $compat['problems'], $compat['error_code'] ?? ErrorCodeRegistry::PLUGIN_VERSION_INCOMPATIBLE);
        }
        foreach ($parsed['manifest']->requires as $dep => $range) {
            if (!$this->registry->isExecutable($dep)) {
                return $this->failState($app, $record->version, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_DEPENDENCY_MISSING) . ': ' . $dep], ErrorCodeRegistry::PLUGIN_DEPENDENCY_MISSING);
            }
        }
        $guard->assertLeaseValid();
        $next = $this->registry->transitionState($app, PluginState::Enabled, ['desired_state' => PluginState::Enabled, 'last_error_code' => null], $guard->currentLease());

        return $this->okState($app, $next->version, $next->state->value);
    }

    /**
     * @return array{result: string, app: string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, state: ?string}
     */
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
        $blocked = $this->enabledDependentsOf($app);
        if ($blocked !== []) {
            return $this->failState($app, $record->version, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_DEPENDENCY_BLOCKED) . ': ' . implode(',', $blocked)], ErrorCodeRegistry::PLUGIN_DEPENDENCY_BLOCKED);
        }
        $guard->assertLeaseValid();
        $next = $this->registry->transitionState($app, PluginState::Disabled, ['desired_state' => PluginState::Disabled, 'last_error_code' => null], $guard->currentLease());

        return $this->okState($app, $next->version, $next->state->value);
    }

    /**
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, release_id?: ?string, state?: ?string, recovery_required?: bool, migration_committed?: bool, rolled_back?: bool}
     */
    private function runUninstall(string $app, LifecycleLockGuard $guard, LifecycleLease $lease, ?LifecycleTask $task = null): array
    {
        if ($this->isLocked()) {
            return $this->fail($app, null, 'gate', ['compiled or production host refuses plugin uninstall'], false, ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN);
        }
        $current = $this->registry->installedVersion($app);
        if ($current === null) {
            return $this->fail($app, null, 'gate', ['插件未安装：' . $app], false, ErrorCodeRegistry::PLUGIN_NOT_INSTALLED);
        }
        $pluginPath = $this->pluginDir . '/' . $app;
        if (!is_dir($pluginPath)) {
            return $this->fail($app, $current, 'gate', ['插件有安装记录但运行目录缺失：' . $pluginPath], false, ErrorCodeRegistry::PLUGIN_FILES_MISSING);
        }
        if ($this->registry instanceof LifecycleRegistry) {
            $blocked = $this->enabledDependentsOf($app);
            if ($blocked !== []) {
                return $this->fail($app, $current, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_DEPENDENCY_BLOCKED) . ': ' . implode(',', $blocked)], false, ErrorCodeRegistry::PLUGIN_DEPENDENCY_BLOCKED);
            }
        }

        $journal = $this->journal();
        try {
            $id = $journal->begin('uninstall', $app, 'keep', $pluginPath);
            $journal->bindRequest($id, $task?->publicId, $lease->fenceToken);
        } catch (\Throwable $error) {
            return $this->fail($app, $current, 'journal', ['操作中断：' . $error->getMessage()], false);
        }

        $backup = $this->workDir . '/backup-' . $app . '-' . $id;
        $previousRecord = $this->registry instanceof LifecycleRegistry ? $this->registry->pluginRecord($app) : null;
        $previousRelease = $this->assemblyPort->currentReleaseId();
        $unregistered = false;
        $stage = 'remove';
        $pending = [];
        try {
            $guard->assertLeaseValid();
            if ($this->registry instanceof LifecycleRegistry && $previousRecord !== null) {
                if ($previousRecord->state === PluginState::Enabled) {
                    $this->registry->transitionState($app, PluginState::Disabled, ['desired_state' => PluginState::Disabled], $guard->currentLease());
                }
                $this->registry->transitionState($app, PluginState::Uninstalling, [
                    'last_request_id' => $task?->id,
                ], $guard->currentLease());
            }
            $this->assemblyPort->sealCurrent($this->repoRoot);
            $journal->setPaths($id, backup: $backup);
            SafeFs::moveGuarded($pluginPath, $backup, [$this->pluginDir], [$this->workDir]);
            $journal->recordFileStep($id, 'backup', $backup, 'committed');
            $journal->mark($id, 'removed');

            $guard->assertLeaseValid();
            $ownedNames = [];
            if ($this->registry instanceof LifecycleRegistry) {
                foreach ($this->registry->ownedObjects($app) as $entry) {
                    $ownedNames[] = $entry->objectName;
                }
                $this->registry->markObjectsState($app, OwnershipRecord::STATE_RETAINED, $guard->currentLease());
                $this->registry->transitionState($app, PluginState::Uninstalled, [
                    'desired_state' => PluginState::Disabled,
                    'resume_state' => null,
                    'active_release_id' => null,
                    'pending_release_id' => null,
                    'residue' => ['retained_objects' => $ownedNames, 'data_retained' => true],
                    'last_error_code' => null,
                ], $guard->currentLease());
            } else {
                $this->registry->recordUninstall($app, false);
            }
            $unregistered = true;
            $journal->mark($id, 'unregistered');

            $stage = 'collect';
            $guard->enterPublish();
            try {
                $candidate = $this->assemblyPort->buildCandidate($this->repoRoot);
                if (!$candidate->succeeded || $candidate->releaseId === null) {
                    $pending = $candidate->problems;
                    throw new LifecycleException($candidate->errorCode ?? ErrorCodeRegistry::ASSEMBLY_INTEGRITY_FAILED, 'collect', array_merge($candidate->problems, ['插件契约收集未通过']));
                }
                $guard->assertLeaseValid();
                $activated = $this->activateFenced($guard, $candidate->releaseId, $previousRelease);
                $journal->recordAssembly($id, $activated);
                if (!$activated->succeeded) {
                    $pending = $activated->problems;
                    throw new LifecycleException($activated->errorCode ?? ErrorCodeRegistry::ASSEMBLY_MISMATCH, 'collect', $activated->problems);
                }
            } finally {
                $guard->leavePublish();
            }

            SafeFs::removeTreeGuarded($backup, [$this->workDir]);
            $journal->mark($id, 'purged');
            $journal->finish($id);

            $result = $this->report('ok', $app, $current, 'done', [], false, false, false);
            $result['state'] = PluginState::Uninstalled->value;
            $result['release_id'] = $this->assemblyPort->currentReleaseId();
            $result['recovery_required'] = false;

            return $result;
        } catch (\Throwable $error) {
            $problems = array_merge($pending, ['操作中断：' . $error->getMessage()]);
            $errorCode = $error instanceof LifecycleException ? $error->errorCode : null;
            $leaseLost = ($error instanceof LifecycleException && $error->errorCode === ErrorCodeRegistry::LIFECYCLE_LEASE_LOST)
                || !$this->leasePort->verify($lease);
            if ($leaseLost) {
                $journal->markUnconfirmed($id, 'lease-lost:' . $app);
                $failed = $this->fail($app, $current, $stage, $problems, false, ErrorCodeRegistry::LIFECYCLE_LEASE_LOST);
                $failed['recovery_required'] = true;

                return $failed;
            }
            $restored = true;
            if (is_dir($backup)) {
                try {
                    SafeFs::moveGuarded($backup, $pluginPath, [$this->workDir], [$this->pluginDir]);
                } catch (\Throwable) {
                    $restored = false;
                }
            }
            if (!$restored) {
                $problems[] = '插件目录未能恢复，需人工核查 ' . $pluginPath;
                $journal->markUnconfirmed($id, 'restore-failed:' . $pluginPath);
                if ($this->registry instanceof LifecycleRegistry) {
                    $this->registry->transitionState($app, PluginState::Broken, [
                        'last_error_code' => ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED,
                    ], $guard->currentLease());
                }
                $failed = $this->fail($app, $current, $stage, $problems, false, ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED);
                $failed['recovery_required'] = true;

                return $failed;
            }
            $this->leasePort->fenced($lease, fn (): AssemblyReceipt => $this->assemblyPort->rollbackTo($previousRelease));
            if ($unregistered) {
                $this->revertRegistry($app, $current, $pluginPath, $problems, $previousRecord, $lease);
            } elseif ($this->registry instanceof LifecycleRegistry && $previousRecord !== null) {
                $this->registry->saveRecord($previousRecord, $guard->currentLease());
            }
            $journal->finish($id);

            return $this->fail($app, $current, $stage, $problems, false, $errorCode);
        }
    }

    /**
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, notes: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, recovery_required: bool}
     */
    private function runRecover(LifecycleLockGuard $guard, LifecycleLease $lease): array
    {
        $journal = $this->journal();
        $notes = [];
        $problems = [];
        $recoveryRequired = false;
        $this->queue?->settleInterrupted($lease->fenceToken);

        foreach ($journal->pendingIds() as $id) {
            $guard->assertLeaseValid();
            $before = $journal->readEntry($id);
            if ($before !== null && $this->journalTerminalCommitted($before)) {
                // 先核对权威终态：终态已提交的 journal 只允许清临时证据，绝不按 placed 反删当前插件目录。
                $outcome = $journal->completeCommitted($id);
            } elseif ($before !== null && $this->journalMigrationIncomplete($before, $guard)) {
                // 迁移账本显示 DDL 已提交而终态未提交，或迁移意图仍未结案（MySQL 8.4 的 DDL 先于账本隐式提交）时，
                // 无法证明安全回滚；保留 journal、标 recovery_required，等待持有效 fence 的执行器做权威前滚/人工核查。
                $outcome = [
                    'status' => 'recovery_required',
                    'notes' => ['migration committed or undetermined without terminal state: ' . $id],
                    'problems' => ['migration committed or undetermined without terminal state: ' . $id],
                    'entry' => $before,
                ];
            } else {
                $outcome = $journal->rollbackDetailed($id);
            }
            foreach ($outcome['notes'] as $note) {
                $notes[] = $note;
            }
            $entry = $outcome['entry'];
            if ($outcome['status'] === 'unparseable' || $outcome['status'] === 'recovery_required') {
                $recoveryRequired = true;
                foreach ($outcome['problems'] as $problem) {
                    $problems[] = $problem;
                }
                $entryApp = is_array($entry) && is_string($entry['app'] ?? null) ? $entry['app'] : '';
                if ($entryApp !== '' && $this->registry instanceof LifecycleRegistry) {
                    $this->markPluginBrokenSafely($entryApp, ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $lease);
                }
                continue;
            }
            $entryApp = is_array($entry) && is_string($entry['app'] ?? null) ? $entry['app'] : '';
            if ($entry !== null && $entryApp !== '' && $this->registry instanceof LifecycleRegistry) {
                $this->reconcileRecoveredPlugin($entry, $lease);
            }
        }

        // 清掉无 journal 的暂存残留
        $leftovers = glob($this->workDir . '/staged-*');
        if ($leftovers !== false) {
            foreach ($leftovers as $dir) {
                if (!is_dir($dir)) {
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

        if (!$recoveryRequired && is_file($this->repoRoot . '/contract/openapi.yaml')) {
            $guard->enterPublish();
            try {
                $previous = $this->assemblyPort->currentReleaseId();
                $candidate = $this->assemblyPort->buildCandidate($this->repoRoot);
                if (!$candidate->succeeded || $candidate->releaseId === null) {
                    $problems = array_merge($problems, $candidate->problems);
                } else {
                    $guard->assertLeaseValid();
                    $activated = $this->activateFenced($guard, $candidate->releaseId, $previous);
                    if (!$activated->succeeded) {
                        $problems = array_merge($problems, $activated->problems);
                    }
                }
            } finally {
                $guard->leavePublish();
            }
        }

        $errorCode = $recoveryRequired
            ? ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED
            : ($problems !== [] ? ErrorCodeRegistry::ASSEMBLY_INTEGRITY_FAILED : null);

        return [
            'result' => $problems === [] && !$recoveryRequired ? 'ok' : 'failed',
            'app' => null,
            'version' => null,
            'stage' => 'recover',
            'problems' => array_values(array_unique($problems)),
            'notes' => $notes,
            'sha256_verified' => false,
            'signature_verified' => false,
            'data_removed' => false,
            'error_code' => $errorCode,
            'recovery_required' => $recoveryRequired,
        ];
    }

    private function activateFenced(LifecycleLockGuard $guard, string $releaseId, ?string $expectedPrevious): AssemblyReceipt
    {
        $lease = $guard->currentLease()
            ?? throw new LifecycleException(ErrorCodeRegistry::LIFECYCLE_LEASE_LOST, 'lease', ['L2_LOST']);

        return $this->leasePort->fenced($lease, fn (): AssemblyReceipt => $this->assemblyPort->activate($releaseId, $expectedPrevious));
    }

    /** @param array<string, mixed> $entry */
    private function journalTerminalCommitted(array $entry): bool
    {
        if (!$this->registry instanceof LifecycleRegistry) {
            return false;
        }
        $app = is_string($entry['app'] ?? null) ? $entry['app'] : '';
        $kind = is_string($entry['kind'] ?? null) ? $entry['kind'] : '';
        if ($app === '' || $kind === '') {
            return false;
        }
        $record = $this->registry->pluginRecord($app);
        if ($record === null) {
            return false;
        }
        $pluginPath = is_string($entry['plugin'] ?? null) ? $entry['plugin'] : $this->pluginDir . '/' . $app;
        $pluginExists = is_dir($pluginPath);
        $receipts = is_array($entry['file_receipts'] ?? null) ? $entry['file_receipts'] : [];
        foreach ($receipts as $receipt) {
            if (!is_array($receipt) || ($receipt['action'] ?? null) !== 'place') {
                continue;
            }
            $sha = is_string($receipt['sha256'] ?? null) ? $receipt['sha256'] : null;
            if ($sha !== null && $record->manifestSha256 !== '' && !hash_equals($record->manifestSha256, $sha)) {
                return false;
            }
        }
        $releaseId = is_string($entry['release_id'] ?? null) ? $entry['release_id'] : null;
        if ($releaseId !== null && $this->assemblyPort->currentReleaseId() !== null
            && !hash_equals((string) $this->assemblyPort->currentReleaseId(), $releaseId)) {
            return false;
        }

        return match ($kind) {
            'install' => $pluginExists && in_array($record->state, [PluginState::Disabled, PluginState::Enabled], true),
            'upgrade' => $pluginExists && in_array($record->state, [PluginState::Disabled, PluginState::Enabled], true),
            'uninstall' => !$pluginExists && $record->state === PluginState::Uninstalled,
            default => false,
        };
    }

    /** @param array<string, mixed> $entry */
    private function journalMigrationIncomplete(array $entry, LifecycleLockGuard $guard): bool
    {
        if ($this->journalTerminalCommitted($entry)) {
            return false;
        }
        $receipts = is_array($entry['migration_receipts'] ?? null) ? $entry['migration_receipts'] : [];
        $receiptCommitted = false;
        $receiptUnconfirmed = false;
        $receiptNamespace = null;
        foreach ($receipts as $receipt) {
            if (!is_array($receipt)) {
                continue;
            }
            if (is_string($receipt['namespace'] ?? null) && $receipt['namespace'] !== '') {
                $receiptNamespace = $receipt['namespace'];
            }
            $applied = is_array($receipt['applied_versions'] ?? null) ? $receipt['applied_versions'] : [];
            if (($receipt['unconfirmed_residue'] ?? false) === true) {
                $receiptUnconfirmed = true;
            }
            if (($receipt['succeeded'] ?? false) === true && $applied !== []) {
                $receiptCommitted = true;
            }
        }
        if ($receiptUnconfirmed) {
            return true;
        }

        // journal 只是线索，迁移账本才是权威：进程可能死在写完账本、写 journal 之前。
        // 账本不可判定、意图未结案或确有 applied 行时，不能声称安全回滚；确定没有 applied 行才允许走文件回滚。
        if ($this->migrationPort instanceof RunnerMigrationPort) {
            [$namespace, $connectionName] = $this->journalMigrationContext($entry, $receiptNamespace);
            if ($namespace !== null) {
                $this->abortRolledBackMigration($this->migrationPort, $guard, $entry, $namespace, $connectionName);
                $inspection = $this->migrationPort->inspectAppliedMigrations($namespace, $connectionName);
                if ($inspection['committed'] !== false) {
                    return true;
                }

                return false;
            }
        }

        return $receiptCommitted;
    }

    /**
     * 进程死在 PostgreSQL 迁移事务内时库里已自动回滚，只剩未结案意图；在迁移锁内核实后结案，
     * 否则它会挡住此后所有迁移。核实不了就保持原样，由调用方按结果不明处理。
     *
     * @param array<string, mixed> $entry
     */
    private function abortRolledBackMigration(RunnerMigrationPort $port, LifecycleLockGuard $guard, array $entry, string $namespace, string $connectionName): void
    {
        $pluginPath = is_string($entry['plugin'] ?? null) ? $entry['plugin'] : '';
        try {
            $guard->enterMigration($port, $connectionName);
            $port->abortRolledBack($namespace, $pluginPath, $connectionName);
        } catch (\Throwable $error) {
            error_log('migration attempt left open: ' . $namespace . ' ' . $error->getMessage());
        } finally {
            $guard->leaveMigration($port, $connectionName);
        }
    }

    /**
     * @param array<string, mixed> $entry
     * @return array{0:?string,1:string}
     */
    private function journalMigrationContext(array $entry, ?string $receiptNamespace): array
    {
        $app = is_string($entry['app'] ?? null) ? $entry['app'] : '';
        $pluginPath = is_string($entry['plugin'] ?? null) ? $entry['plugin'] : ($app !== '' ? $this->pluginDir . '/' . $app : '');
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

    /** @param array<string, mixed> $entry */
    private function reconcileRecoveredPlugin(array $entry, LifecycleLease $lease): void
    {
        if (!$this->registry instanceof LifecycleRegistry) {
            return;
        }
        $app = is_string($entry['app'] ?? null) ? $entry['app'] : '';
        $kind = is_string($entry['kind'] ?? null) ? $entry['kind'] : '';
        if ($app === '' || $kind === '') {
            return;
        }
        $record = $this->registry->pluginRecord($app);
        if ($record === null) {
            return;
        }
        $pluginPath = is_string($entry['plugin'] ?? null) ? $entry['plugin'] : null;
        $pluginExists = $pluginPath !== null && is_dir($pluginPath);
        if ($kind === 'install' && !$pluginExists && $record->state === PluginState::Installing) {
            $this->registry->transitionState($record->code, PluginState::Uninstalled, ['last_error_code' => null], $lease);
        } elseif ($kind === 'upgrade' && $pluginExists && $record->state === PluginState::Upgrading) {
            $target = $record->resumeState ?? PluginState::Disabled;
            $this->registry->transitionState($record->code, $target, ['resume_state' => null, 'pending_release_id' => null, 'last_error_code' => null], $lease);
        } elseif ($kind === 'uninstall' && $record->state === PluginState::Uninstalling) {
            $target = $pluginExists ? PluginState::Disabled : PluginState::Uninstalled;
            $this->registry->transitionState($record->code, $target, ['last_error_code' => null], $lease);
        }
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
        $guard = new LifecycleLockGuard($this->leasePort);
        try {
            $lease = $guard->acquireLease();
        } catch (LifecycleException $error) {
            $this->lockTrace = $guard->trace();

            return $this->fail(null, null, $error->stage, $error->problems !== [] ? $error->problems : [$error->getMessage()], false, $error->errorCode);
        }

        try {
            return $this->applyPackageWithGuard($zipFile, $sha256, $signatureFile, $allowUnsigned, $kind, $guard, $lease);
        } finally {
            $guard->releaseLease();
            $this->lockTrace = $guard->trace();
        }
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
        $signature = PackageSignature::checkPackage($zipFile, $signatureFile, $this->trustStore->load(), $allowUnsigned);
        if ($signature['problems'] !== []) {
            return $this->fail(null, null, 'signature', $signature['problems'], $shaOk, ErrorCodeRegistry::PLUGIN_SIGNATURE_INVALID);
        }
        $packageDigest = hash_file('sha256', $zipFile);
        $seen = PackageArchive::inspect($zipFile, $sha256);
        if ($seen['manifest'] === null || $seen['payload'] === null) {
            return $this->fail(null, null, 'inspect', $seen['problems'], $shaOk, $seen['error_code'] ?? ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID);
        }
        $manifest = $seen['manifest'];
        $app = $manifest->app;
        $pluginPath = $this->pluginDir . '/' . $app;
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

        $journal = $this->journal();
        try {
            $id = $journal->begin($kind, $app, 'keep', $pluginPath);
            $journal->bindRequest($id, $task?->publicId, $lease->fenceToken);
        } catch (\Throwable $error) {
            return $this->fail($app, $manifest->version, 'journal', ['操作中断：' . $error->getMessage()], $shaOk);
        }

        $staged = $this->workDir . '/staged-' . $id;
        $backup = $this->workDir . '/backup-' . $app . '-' . $id;
        $previousRelease = $this->assemblyPort->currentReleaseId();
        $registered = false;
        $unconfirmedResidue = false;
        $migrationCommitted = false;
        $migrationDirty = false;
        $stage = 'extract';
        $pending = [];
        try {
            $guard->assertLeaseValid();
            $this->ensurePluginDir();
            PackageArchive::unpack($zipFile, $seen['payload'], $staged, $manifest);
            $journal->setPaths($id, staged: $staged);
            $journal->recordFileStep($id, 'stage', $staged, 'committed');
            $journal->mark($id, 'staged');

            // 读取原始 manifest JSON，执行 N06 结构化兼容与保留字/前缀校验
            $rawManifest = $this->readRawManifest($staged . '/manifest.json');
            $manifestDigest = hash_file('sha256', $staged . '/manifest.json');
            if (!is_string($manifestDigest) || preg_match('/^[a-f0-9]{64}$/', $manifestDigest) !== 1) {
                throw new LifecycleException(ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID, 'gate', ['cannot calculate real manifest_sha256']);
            }
            $existingRecords = $lifecycleRegistry !== null ? $lifecycleRegistry->allRecords() : [];
            $migrationSpec = $rawManifest['migrations'] ?? null;
            if (is_array($migrationSpec) && $migrationSpec !== [] && $this->migrationPort === null) {
                $pending = ['plugin declares database migrations but executor has no real migration port'];
                $stage = 'gate';
                throw new LifecycleException(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, 'gate', $pending);
            }
            $compat = $this->compatGate->check($manifest, $rawManifest, $existingRecords, $this->registry);
            if (!$compat['ok']) {
                $pending = $compat['problems'];
                $stage = 'gate';
                throw new LifecycleException($compat['error_code'] ?? ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID, 'gate', $compat['problems']);
            }

            // 写过渡态：升级时不提前覆盖 version，保留 resume_state
            if ($lifecycleRegistry !== null) {
                if ($kind === 'install') {
                    $lifecycleRegistry->transitionState($app, PluginState::Installing, [
                        'name' => $app,
                        'version' => $manifest->version,
                        'desired_state' => PluginState::Disabled,
                        'manifest_sha256' => $manifestDigest,
                        'package_sha256' => is_string($packageDigest) ? $packageDigest : null,
                        'publisher_key_id' => is_string($signature['key_id'] ?? null) ? $signature['key_id'] : null,
                        'database_requirements' => is_array($rawManifest['database_requirements'] ?? null) ? $rawManifest['database_requirements'] : [],
                        'migration_namespace' => $this->resolveMigrationNamespace($app, $rawManifest),
                        'last_request_id' => $task?->id,
                        'last_error_code' => null,
                    ], $guard->currentLease());
                } else {
                    $resume = $previousRecord !== null && $previousRecord->state === PluginState::Enabled
                        ? PluginState::Enabled
                        : PluginState::Disabled;
                    $lifecycleRegistry->transitionState($app, PluginState::Upgrading, [
                        'resume_state' => $resume,
                        'last_request_id' => $task?->id,
                        'last_error_code' => null,
                    ], $guard->currentLease());
                }
            }

            $stage = 'place';
            $this->assemblyPort->sealCurrent($this->repoRoot);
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
                    $migReceipt = $migrationPort->migrate($app, $namespace, $pluginPath, $this->dbDriver, [
                        'kind' => $kind,
                        'reinstall' => $reinstallRetained,
                        'request_id' => $task?->id,
                        'connection' => $connectionName,
                    ]);
                    $journal->recordMigration($id, $migReceipt);
                    if ($migReceipt->appliedVersions !== []) {
                        $migrationCommitted = true;
                    }
                    if (!$migReceipt->succeeded) {
                        $unconfirmedResidue = $migReceipt->unconfirmedResidue;
                        $migrationDirty = $unconfirmedResidue;
                        if ($unconfirmedResidue) {
                            $journal->markUnconfirmed($id, 'migration-unconfirmed:' . $migReceipt->batchId);
                        }
                        throw new LifecycleException(
                            $migReceipt->errorCode ?? ($unconfirmedResidue ? ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED : ErrorCodeRegistry::INTERNAL_ERROR),
                            'migrate',
                            $migReceipt->detail !== null ? [$migReceipt->detail] : [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED)],
                            $unconfirmedResidue,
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
            $activatedReleaseId = null;
            $guard->enterPublish();
            try {
                $candidate = $this->assemblyPort->buildCandidate($this->repoRoot);
                if (!$candidate->succeeded || $candidate->releaseId === null) {
                    $pending = $candidate->problems;
                    throw new LifecycleException($candidate->errorCode ?? ErrorCodeRegistry::PLUGIN_CONTRACT_CONFLICT, 'collect', array_merge($candidate->problems, ['插件契约收集未通过']));
                }
                // 激活前强制复核 L2 租约：租约丢失绝不得激活新制品
                $guard->assertLeaseValid();
                $activated = $this->activateFenced($guard, $candidate->releaseId, $previousRelease);
                $journal->recordAssembly($id, $activated);
                if (!$activated->succeeded) {
                    $pending = $activated->problems;
                    throw new LifecycleException($activated->errorCode ?? ErrorCodeRegistry::ASSEMBLY_MISMATCH, 'collect', $activated->problems);
                }
                $activatedReleaseId = $activated->releaseId;
            } finally {
                $guard->leavePublish();
            }

            // 终态落库前再次复核 L2 租约，防脑裂写成功态
            $stage = 'register';
            $guard->assertLeaseValid();
            if ($lifecycleRegistry !== null) {
                $targetState = $kind === 'upgrade'
                    ? ($previousRecord !== null && $previousRecord->state === PluginState::Enabled ? PluginState::Enabled : PluginState::Disabled)
                    : PluginState::Disabled;
                $lifecycleRegistry->transitionState($app, $targetState, [
                    'name' => $app,
                    'version' => $manifest->version,
                    'resume_state' => null,
                    'desired_state' => $targetState,
                    'active_release_id' => $activatedReleaseId,
                    'pending_release_id' => null,
                    'manifest_sha256' => $digest,
                    'package_sha256' => is_string($packageDigest) ? $packageDigest : null,
                    'publisher_key_id' => is_string($signature['key_id'] ?? null) ? $signature['key_id'] : null,
                    'residue' => null,
                    'last_error_code' => null,
                ], $guard->currentLease());
            } else {
                $this->registry->recordInstall($app, $app, $manifest->version, $digest);
            }
            $registered = true;
            $journal->mark($id, 'registered');

            if (is_dir($backup)) {
                SafeFs::removeTreeGuarded($backup, [$this->workDir]);
            }
            $journal->finish($id);

            $result = $this->report('ok', $app, $manifest->version, 'done', [], $shaOk, $signature['verified'], false);
            $result['release_id'] = $activatedReleaseId;
            $result['state'] = $this->registry instanceof LifecycleRegistry
                ? ($this->registry->pluginRecord($app)?->state->value)
                : 'installed';
            $result['recovery_required'] = false;

            return $result;
        } catch (\Throwable $error) {
            $problems = array_merge($pending, ['操作中断：' . $error->getMessage()]);
            $errorCode = $error instanceof LifecycleException ? $error->errorCode : null;
            if ($error instanceof LifecycleException && $error->recoveryRequired) {
                $unconfirmedResidue = true;
            }
            $leaseLost = $error instanceof LifecycleException && $error->errorCode === ErrorCodeRegistry::LIFECYCLE_LEASE_LOST;
            if ($migrationCommitted) {
                // 迁移账本已经提交后，任何后续失败都不能自称整体已回滚；
                // 保留 journal 与现场证据，交给恢复流程按账本/装配指针权威核对。
                $unconfirmedResidue = true;
                $migrationDirty = true;
                $journal->markUnconfirmed($id, 'migration-committed-terminal-incomplete:' . $app);
            }
            if (!$leaseLost && !$this->leasePort->verify($lease)) {
                $leaseLost = true;
            }
            if ($leaseLost) {
                // 失租后禁止任何共享回写/回滚；只保留本地证据，等待新 fence 执行器接管。
                $unconfirmedResidue = true;
                $journal->markUnconfirmed($id, 'lease-lost:' . $app);
            } elseif ($migrationDirty) {
                // 库结构已经部分前进（或结果不明）：保留现场、备份与 journal，绝不恢复成可执行的旧态。
                $this->markPluginBrokenSafely($app, ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $lease);
            } else {
                $this->leasePort->fenced($lease, fn (): AssemblyReceipt => $this->assemblyPort->rollbackTo($previousRelease));
                $this->undoPlace($id, $app, $pluginPath, $registered, $current, $previousRecord, $unconfirmedResidue, $problems, $lease);
            }

            $failed = $this->fail(
                $app,
                $manifest->version,
                $stage,
                $problems,
                $shaOk,
                $leaseLost ? ErrorCodeRegistry::LIFECYCLE_LEASE_LOST : ($unconfirmedResidue ? ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED : $errorCode),
            );
            $failed['recovery_required'] = $unconfirmedResidue;
            $failed['migration_committed'] = $migrationCommitted;
            $failed['rolled_back'] = !$migrationCommitted && !$unconfirmedResidue;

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
        if ($kind === 'install') {
            if ($previousRecord !== null && $previousRecord->state === PluginState::Broken) {
                return ['problems' => [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_BROKEN)], 'error_code' => ErrorCodeRegistry::PLUGIN_BROKEN];
            }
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
            } elseif ($current === $manifest->version) {
                $problems[] = '目标版本与已装版本相同，不算升级：' . $current;
                $errorCode = ErrorCodeRegistry::PLUGIN_DOWNGRADE_FORBIDDEN;
            } elseif (KernelApiVersion::isSemver($current) && KernelApiVersion::compare($manifest->version, $current) < 0) {
                $problems[] = ErrorText::forCode(ErrorCodeRegistry::PLUGIN_DOWNGRADE_FORBIDDEN) . ': ' . $current . ' -> ' . $manifest->version;
                $errorCode = ErrorCodeRegistry::PLUGIN_DOWNGRADE_FORBIDDEN;
            }
            if ($current !== null && !is_dir($pluginPath)) {
                $problems[] = '插件有安装记录但运行目录缺失：' . $pluginPath;
                $errorCode ??= ErrorCodeRegistry::PLUGIN_FILES_MISSING;
            }
        }
        if (!KernelApiVersion::satisfies($manifest->kernelApiMin, $manifest->kernelApiMax)) {
            $problems[] = '插件要求 kernel_api ' . $manifest->kernelApiMin . '~' . $manifest->kernelApiMax
                . '，当前宿主 ' . KernelApiVersion::CURRENT;
            $errorCode ??= ErrorCodeRegistry::PLUGIN_VERSION_INCOMPATIBLE;
        }
        if (!in_array($this->dbDriver, $manifest->databases, true)) {
            $problems[] = '插件不支持目标数据库 ' . $this->dbDriver . '（声明：' . implode(',', $manifest->databases) . '）';
            $errorCode ??= ErrorCodeRegistry::PLUGIN_DB_INCOMPATIBLE;
        }
        $installed = $this->registry->installedVersions();
        foreach ($manifest->requires as $dep => $range) {
            $ends = explode(',', $range);
            $depMin = trim($ends[0]);
            $depMax = trim($ends[1] ?? '');
            $depVersion = $installed[$dep] ?? null;
            if ($depVersion === null) {
                $problems[] = '依赖插件未安装：' . $dep . '（要求 ' . $range . '）';
                $errorCode ??= ErrorCodeRegistry::PLUGIN_DEPENDENCY_MISSING;
            } elseif (!KernelApiVersion::isSemver($depVersion)
                || KernelApiVersion::compare($depVersion, $depMin) < 0
                || KernelApiVersion::compare($depVersion, $depMax) > 0) {
                $problems[] = '依赖插件 ' . $dep . ' 版本 ' . $depVersion . ' 不在区间 ' . $range;
                $errorCode ??= ErrorCodeRegistry::PLUGIN_DEPENDENCY_MISSING;
            }
        }

        return ['problems' => $problems, 'error_code' => $errorCode];
    }

    /**
     * 安装/升级失败后的原地回滚：文件按 journal 恢复，账本回写原值；
     * 若存在未确认残留（如 MySQL DDL 隐式提交中断），保留 journal 并置插件为 broken。
     *
     * @param list<string> $problems
     */
    private function undoPlace(
        string $id,
        string $app,
        string $pluginPath,
        bool $registered,
        ?string $current,
        ?PluginRecord $previousRecord,
        bool &$unconfirmedResidue,
        array &$problems,
        ?LifecycleLease $lease = null,
    ): void {
        $outcome = $this->journal()->rollbackDetailed($id);
        if ($outcome['status'] === 'missing' || $outcome['status'] === 'unparseable') {
            $problems[] = 'journal 缺失，文件回滚未完成，需人工核查 ' . $pluginPath;
            $unconfirmedResidue = true;
        } elseif ($outcome['status'] === 'recovery_required') {
            $unconfirmedResidue = true;
            foreach ($outcome['problems'] as $problem) {
                $problems[] = $problem;
            }
        }

        if ($unconfirmedResidue) {
            if ($this->registry instanceof LifecycleRegistry) {
                $this->markPluginBrokenSafely($app, ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $lease);
            }

            return;
        }

        if (!$this->registry instanceof LifecycleRegistry && !$registered) {
            return;
        }
        try {
            if ($this->registry instanceof LifecycleRegistry) {
                if ($previousRecord !== null) {
                    $this->registry->saveRecord($previousRecord, $lease);
                } else {
                    $existing = $this->registry->pluginRecord($app);
                    if ($existing !== null) {
                        $this->registry->transitionState($app, PluginState::Uninstalled, ['last_error_code' => null], $lease);
                    }
                }
            } elseif ($current === null) {
                $this->registry->recordUninstall($app, false);
            } else {
                $digest = is_file($pluginPath . '/manifest.json')
                    ? hash_file('sha256', $pluginPath . '/manifest.json')
                    : false;
                $this->registry->recordInstall($app, $app, $current, is_string($digest) ? $digest : '');
            }
        } catch (\Throwable $error) {
            $problems[] = '账本回写失败：' . $error->getMessage();
        }
    }

    /** @param list<string> $problems */
    private function revertRegistry(string $app, string $current, string $pluginPath, array &$problems, ?PluginRecord $previousRecord = null, ?LifecycleLease $lease = null): void
    {
        try {
            if ($this->registry instanceof LifecycleRegistry && $previousRecord !== null) {
                $this->registry->saveRecord($previousRecord, $lease);

                return;
            }
            $digest = is_file($pluginPath . '/manifest.json')
                ? hash_file('sha256', $pluginPath . '/manifest.json')
                : false;
            $this->registry->recordInstall($app, $app, $current, is_string($digest) ? $digest : '');
        } catch (\Throwable $error) {
            $problems[] = '账本回写失败：' . $error->getMessage();
        }
    }

    private function ownershipEntryShapeValid(OwnershipRecord $entry): bool
    {
        return trim($entry->databaseIdentity) !== ''
            && trim($entry->schemaName) !== ''
            && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/', $entry->schemaName) === 1
            && in_array($entry->objectType, ['table', 'view', 'sequence', 'index'], true)
            && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/', $entry->objectName) === 1
            && preg_match('/^[a-f0-9]{64}$/', $entry->definitionHash) === 1;
    }

    /** @return list<string> */
    private function installedDependentsOf(string $app): array
    {
        return $this->dependentsOf($app, false);
    }

    /** @return list<string> */
    private function dependentsOf(string $app, bool $executableOnly): array
    {
        if (!$this->registry instanceof LifecycleRegistry) {
            return [];
        }
        $dependents = [];
        foreach ($this->registry->allRecords() as $record) {
            if ($record->code === $app) {
                continue;
            }
            if ($executableOnly ? !$record->isExecutable() : !$record->state->isInstalled()) {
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

    /**
     * 查找当前所有处于 enabled 状态且依赖指定插件的其他插件。
     *
     * @return list<string>
     */
    private function enabledDependentsOf(string $app): array
    {
        if (!$this->registry instanceof LifecycleRegistry) {
            return [];
        }
        $dependents = [];
        foreach ($this->registry->allRecords() as $record) {
            if ($record->code === $app || !$record->isExecutable()) {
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

    private function journal(): PackageJournal
    {
        return new PackageJournal($this->workDir, $this->pluginDir);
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

    /**
     * @param list<string> $problems
     * @return array{result: string, app: string, version: ?string, stage: string, problems: list<string>, purged_objects: list<string>, error_code: ?string, recovery_required: bool}
     */
    private function purgeFail(string $app, ?string $version, string $stage, array $problems, string $errorCode, bool $recoveryRequired = false): array
    {
        return [
            'result' => 'failed',
            'app' => $app,
            'version' => $version,
            'stage' => $stage,
            'problems' => $problems,
            'purged_objects' => [],
            'error_code' => $errorCode,
            'recovery_required' => $recoveryRequired,
        ];
    }
}
