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

/**
 * 插件生命周期唯一执行器与恢复系统（N07 核心）：
 * - 统一承接安装、升级、启用、停用、卸载、保留数据重装、恢复与离线受控清理；
 * - 网页通道与 CLI 通道共用统一申请队列，由本执行器串行认领；
 * - 严格按冻结加锁顺序（L2 生命周期租约 -> L3 目标库迁移锁 -> 释放 L3 -> L4 装配发布切换 -> 复核 L2 -> 释放 L2）执行；
 * - 卸载永远保留业务数据表（D03 红线），未确认残留绝不得报告为成功。
 */
final class PackageExecutor implements LifecycleClaimExecutor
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
        private readonly ?LifecycleExecutionAuthorizer $executionAuthorizer = null,
    ) {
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
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, release_id?: ?string, state?: ?string, recovery_required?: bool}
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
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, release_id?: ?string, state?: ?string, recovery_required?: bool}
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
            $record = $this->registry->pluginRecord($app);
            if ($record === null || $record->state === PluginState::Uninstalled) {
                return $this->failState($app, null, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_NOT_INSTALLED)], ErrorCodeRegistry::PLUGIN_NOT_INSTALLED);
            }
            if ($record->state === PluginState::Enabled) {
                return $this->failState($app, $record->version, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_ALREADY_ENABLED)], ErrorCodeRegistry::PLUGIN_ALREADY_ENABLED);
            }
            if ($record->state === PluginState::Broken) {
                return $this->failState($app, $record->version, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_BROKEN)], ErrorCodeRegistry::PLUGIN_BROKEN);
            }
            if ($record->state !== PluginState::Disabled) {
                return $this->failState($app, $record->version, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_STATE_INVALID)], ErrorCodeRegistry::PLUGIN_STATE_INVALID);
            }
            $pluginPath = $this->pluginDir . '/' . $app;
            if (!is_dir($pluginPath) || !is_file($pluginPath . '/manifest.json')) {
                return $this->failState($app, $record->version, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_FILES_MISSING)], ErrorCodeRegistry::PLUGIN_FILES_MISSING);
            }
            $rawManifest = file_get_contents($pluginPath . '/manifest.json');
            if (is_string($rawManifest)) {
                $parsed = PluginPackageManifest::parse($rawManifest);
                if ($parsed['manifest'] !== null) {
                    foreach ($parsed['manifest']->requires as $dep => $range) {
                        if (!$this->registry->isExecutable($dep)) {
                            return $this->failState(
                                $app,
                                $record->version,
                                'gate',
                                [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_DEPENDENCY_MISSING) . ': ' . $dep],
                                ErrorCodeRegistry::PLUGIN_DEPENDENCY_MISSING,
                            );
                        }
                    }
                }
            }
            $guard->assertLeaseValid();
            $next = $this->registry->transitionState($app, PluginState::Enabled, [
                'desired_state' => PluginState::Enabled,
                'last_error_code' => null,
            ]);

            return $this->okState($app, $next->version, $next->state->value);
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
            ]);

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
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, release_id?: ?string, state?: ?string, recovery_required?: bool}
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
            if (
                !$approval->drainedVerified
                || !$approval->manifestVerified
                || trim($approval->recoveryPointRef) === ''
                || trim($approval->approvalRef) === ''
                || trim($approval->actorRef) === ''
                || $approval->confirmApp !== $app
            ) {
                return $this->purgeFail($app, $record->version, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_PURGE_FORBIDDEN)], ErrorCodeRegistry::PLUGIN_PURGE_FORBIDDEN);
            }
            // 3. 无运行中或已装插件依赖本插件
            $dependents = $this->enabledDependentsOf($app);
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
                if ($entry->pluginCode !== $app || $entry->databaseIdentity !== $approval->databaseIdentity) {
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
                    ]);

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
                        ]);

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
                    $purged[] = $entry->objectName;
                    $journal->mark($journalId, 'dropped:' . $entry->objectName);
                }
            } catch (\Throwable $error) {
                $journal->markUnconfirmed($journalId, 'purge-error:' . $error->getMessage());
                $this->registry->transitionState($app, PluginState::Broken, [
                    'last_error_code' => ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED,
                ]);
                $code = $error instanceof LifecycleException ? $error->errorCode : ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED;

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
            $this->registry->purgePlugin($app);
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
            // 新租约成立即证明旧持约者已失去写入资格；其遗留 running 必须先进入持久恢复协议。
            $this->queue->markInterruptedForRecovery();
            $recoveryTask = $this->queue->claimRecovery($this->executorId, $lease->fenceToken);
            if ($recoveryTask !== null) {
                $this->queue->updateProgress($recoveryTask->publicId, $lease->fenceToken, [
                    'stage' => 'recover',
                    'progress' => 15,
                ], $recoveryTask->attemptNo);
                $recoveryResult = $this->runRecover($guard, $lease);
                $guard->assertLeaseValid();
                $recoveryRequired = $recoveryResult['recovery_required'];
                $clean = $recoveryResult['result'] === 'ok' && !$recoveryRequired;
                $errorCode = is_string($recoveryResult['error_code'] ?? null)
                    ? $recoveryResult['error_code']
                    : ErrorCodeRegistry::WRITE_OUTCOME_UNKNOWN;
                $finishedTask = $this->queue->finish(
                    $recoveryTask->publicId,
                    $lease->fenceToken,
                    LifecycleTask::STATE_FAILED,
                    [
                        'stage' => 'recover',
                        'progress' => 100,
                        'rolled_back' => $clean,
                        'recovery_required' => $recoveryRequired,
                        'error_code' => $errorCode,
                        'error_message' => $recoveryResult['problems'] !== []
                            ? implode('; ', $recoveryResult['problems'])
                            : ErrorText::forCode($errorCode),
                    ],
                    $recoveryTask->attemptNo,
                );

                return ['claimed' => true, 'task' => $finishedTask, 'result' => $recoveryResult];
            }
            $task = $this->queue->claim($this->executorId, $lease->fenceToken, $publicId);
            if ($task === null) {
                return ['claimed' => false, 'task' => null, 'result' => null];
            }
            $this->queue->updateProgress($task->publicId, $lease->fenceToken, [
                'stage' => 'running',
                'progress' => 15,
            ], $task->attemptNo);
            $result = $this->dispatchTask($task, $guard, $lease);
            $guard->assertLeaseValid();

            $succeeded = ($result['result'] ?? 'failed') === 'ok';
            $recoveryRequired = ($result['recovery_required'] ?? false) === true;
            $authzRevoked = ($result['stage'] ?? null) === 'authorize'
                && ($result['error_code'] ?? null) === ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN;
            $finishedTask = $this->queue->finish(
                $task->publicId,
                $lease->fenceToken,
                $succeeded ? LifecycleTask::STATE_SUCCEEDED : ($authzRevoked ? LifecycleTask::STATE_CANCELLED : LifecycleTask::STATE_FAILED),
                [
                    'stage' => is_string($result['stage'] ?? null) ? $result['stage'] : 'done',
                    'progress' => $succeeded ? 100 : 0,
                    'rolled_back' => !$succeeded && !$recoveryRequired,
                    'recovery_required' => $recoveryRequired,
                    'release_id' => is_string($result['release_id'] ?? null) ? $result['release_id'] : null,
                    'error_code' => is_string($result['error_code'] ?? null) ? $result['error_code'] : null,
                    'error_message' => is_array($result['problems'] ?? null) && $result['problems'] !== []
                        ? implode('; ', array_map(static fn (mixed $v): string => is_string($v) ? $v : '', $result['problems']))
                        : null,
                ],
                $task->attemptNo,
            );

            return ['claimed' => true, 'task' => $finishedTask, 'result' => $result];
        } catch (LifecycleException $error) {
            if ($task !== null) {
                try {
                    $task = $this->queue->finish($task->publicId, $lease->fenceToken, LifecycleTask::STATE_FAILED, [
                        'stage' => $error->stage,
                        'recovery_required' => $error->recoveryRequired,
                        'error_code' => $error->errorCode,
                        'error_message' => $error->getMessage(),
                    ], $task->attemptNo);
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
        if ($record->state === PluginState::Disabled) {
            return PluginRuntimeState::Blocked;
        }

        return PluginRuntimeState::Ready;
    }

    /** @return array<string, mixed> */
    private function dispatchTask(LifecycleTask $task, LifecycleLockGuard $guard, LifecycleLease $lease): array
    {
        if ($this->executionAuthorizer !== null) {
            $authError = $this->executionAuthorizer->authorizationError($task);
            if ($authError !== null) {
                return $this->fail($task->targetCode, $task->fromVersion, 'authorize', [ErrorText::forCode($authError)], false, $authError);
            }
        }
        $stateProblem = $this->expectedStateProblem($task);
        if ($stateProblem !== null) {
            return $stateProblem;
        }
        $payload = $task->payload;
        $zip = is_string($payload['zip'] ?? null) ? $payload['zip'] : '';
        $sha = is_string($payload['sha256'] ?? null) ? $payload['sha256'] : null;
        $sig = is_string($payload['signature'] ?? null) ? $payload['signature'] : null;
        $allowUnsigned = ($payload['allow_unsigned'] ?? false) === true;

        return match ($task->kind) {
            'plugin_install', 'install' => $this->applyPackageWithGuard($zip, $sha, $sig, $allowUnsigned, 'install', $guard, $lease, $task),
            'plugin_upgrade', 'upgrade' => $this->applyPackageWithGuard($zip, $sha, $sig, $allowUnsigned, 'upgrade', $guard, $lease, $task),
            'plugin_uninstall', 'uninstall' => $task->purgeRequested
                ? $this->fail($task->targetCode, $task->fromVersion, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_PURGE_FORBIDDEN)], false, ErrorCodeRegistry::PLUGIN_PURGE_FORBIDDEN)
                : $this->runUninstall($task->targetCode, $guard, $lease, $task),
            'plugin_enable', 'enable' => $this->enableWithinLease($task->targetCode, $guard, $task),
            'plugin_disable', 'disable' => $this->disableWithinLease($task->targetCode, $guard, $task),
            'plugin_recover', 'recover' => $this->runRecover($guard, $lease),
            default => $this->fail($task->targetCode, null, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN)], false, ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN),
        };
    }

    /** @return array<string, mixed>|null */
    private function expectedStateProblem(LifecycleTask $task): ?array
    {
        if ($task->expectedStateVersion === null) {
            return null;
        }
        if (!$this->registry instanceof LifecycleRegistry) {
            return $this->fail($task->targetCode, $task->fromVersion, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN)], false, ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN);
        }
        $record = $this->registry->pluginRecord($task->targetCode);
        if ($record === null || $record->stateVersion !== $task->expectedStateVersion) {
            return $this->fail($task->targetCode, $task->fromVersion, 'gate', [ErrorText::forCode(ErrorCodeRegistry::STALE_VERSION)], false, ErrorCodeRegistry::STALE_VERSION);
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function enableWithinLease(string $app, LifecycleLockGuard $guard, LifecycleTask $task): array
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
        if (!is_dir($this->pluginDir . '/' . $app)) {
            return $this->failState($app, $record->version, 'gate', [ErrorText::forCode(ErrorCodeRegistry::PLUGIN_FILES_MISSING)], ErrorCodeRegistry::PLUGIN_FILES_MISSING);
        }
        $guard->assertLeaseValid();
        $next = $this->registry->transitionState($app, PluginState::Enabled, ['desired_state' => PluginState::Enabled, 'last_error_code' => null], $task->expectedStateVersion, $task);

        return $this->okState($app, $next->version, $next->state->value);
    }

    /** @return array<string, mixed> */
    private function disableWithinLease(string $app, LifecycleLockGuard $guard, LifecycleTask $task): array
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
        $next = $this->registry->transitionState($app, PluginState::Disabled, ['desired_state' => PluginState::Disabled, 'last_error_code' => null], $task->expectedStateVersion, $task);

        return $this->okState($app, $next->version, $next->state->value);
    }

    /**
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, release_id?: ?string, state?: ?string, recovery_required?: bool}
     */
    private function runUninstall(string $app, LifecycleLockGuard $guard, LifecycleLease $lease, ?LifecycleTask $task = null): array
    {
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
                    $this->registry->transitionState($app, PluginState::Disabled, ['desired_state' => PluginState::Disabled]);
                }
                $this->registry->transitionState($app, PluginState::Uninstalling, [
                    'last_request_id' => $task?->id,
                ]);
            }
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
                $this->registry->markObjectsState($app, OwnershipRecord::STATE_RETAINED);
                $this->registry->transitionState($app, PluginState::Uninstalled, [
                    'desired_state' => PluginState::Disabled,
                    'resume_state' => null,
                    'active_release_id' => null,
                    'pending_release_id' => null,
                    'residue' => ['retained_objects' => $ownedNames, 'data_retained' => true],
                    'last_error_code' => null,
                ]);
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
                $activated = $this->assemblyPort->activate($candidate->releaseId, $previousRelease);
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
                    ]);
                }
                $failed = $this->fail($app, $current, $stage, $problems, false, ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED);
                $failed['recovery_required'] = true;

                return $failed;
            }
            $this->assemblyPort->rollbackTo($previousRelease);
            if ($unregistered) {
                $this->revertRegistry($app, $current, $pluginPath, $problems, $previousRecord);
            } elseif ($this->registry instanceof LifecycleRegistry && $previousRecord !== null) {
                $this->registry->saveRecord($previousRecord);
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

        foreach ($journal->pendingIds() as $id) {
            $guard->assertLeaseValid();
            $outcome = $journal->rollbackDetailed($id);
            foreach ($outcome['notes'] as $note) {
                $notes[] = $note;
            }
            $entry = $outcome['entry'];
            if ($outcome['status'] === 'unparseable' || $outcome['status'] === 'recovery_required') {
                $recoveryRequired = true;
                foreach ($outcome['problems'] as $problem) {
                    $problems[] = $problem;
                }
                if ($entry !== null && $entry['app'] !== '' && $this->registry instanceof LifecycleRegistry) {
                    $this->markPluginBrokenSafely($entry['app'], ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED);
                }
                continue;
            }
            if ($entry !== null && $entry['app'] !== '' && $this->registry instanceof LifecycleRegistry) {
                $this->reconcileRecoveredPlugin($entry);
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
                        $this->registry->transitionState($record->code, PluginState::Uninstalled, ['last_error_code' => null]);
                        $notes[] = 'reconciled installing -> uninstalled: ' . $record->code;
                    } elseif ($record->state === PluginState::Uninstalling && !is_dir($pluginPath)) {
                        $this->registry->transitionState($record->code, PluginState::Uninstalled, ['last_error_code' => null]);
                        $notes[] = 'reconciled uninstalling -> uninstalled: ' . $record->code;
                    } else {
                        $recoveryRequired = true;
                        $this->markPluginBrokenSafely($record->code, ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED);
                        $problems[] = ErrorText::forCode(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED) . ': ' . $record->code;
                    }
                }
            }
        }

        if (is_file($this->repoRoot . '/contract/openapi.yaml')) {
            $guard->enterPublish();
            try {
                $previous = $this->assemblyPort->currentReleaseId();
                $candidate = $this->assemblyPort->buildCandidate($this->repoRoot);
                if (!$candidate->succeeded || $candidate->releaseId === null) {
                    $problems = array_merge($problems, $candidate->problems);
                } else {
                    $guard->assertLeaseValid();
                    $activated = $this->assemblyPort->activate($candidate->releaseId, $previous);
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

    /**
     * @param array{kind: string, app: string, plugin: ?string} $entry
     */
    private function reconcileRecoveredPlugin(array $entry): void
    {
        if (!$this->registry instanceof LifecycleRegistry) {
            return;
        }
        $record = $this->registry->pluginRecord($entry['app']);
        if ($record === null) {
            return;
        }
        $pluginExists = is_string($entry['plugin']) && is_dir($entry['plugin']);
        if ($entry['kind'] === 'install' && !$pluginExists && $record->state === PluginState::Installing) {
            $this->registry->transitionState($record->code, PluginState::Uninstalled, ['last_error_code' => null]);
        } elseif ($entry['kind'] === 'upgrade' && $pluginExists && $record->state === PluginState::Upgrading) {
            $target = $record->resumeState ?? PluginState::Disabled;
            $this->registry->transitionState($record->code, $target, ['resume_state' => null, 'pending_release_id' => null, 'last_error_code' => null]);
        } elseif ($entry['kind'] === 'uninstall' && $record->state === PluginState::Uninstalling) {
            $target = $pluginExists ? PluginState::Disabled : PluginState::Uninstalled;
            $this->registry->transitionState($record->code, $target, ['last_error_code' => null]);
        }
    }

    private function markPluginBrokenSafely(string $app, string $errorCode): void
    {
        if (!$this->registry instanceof LifecycleRegistry) {
            return;
        }
        $record = $this->registry->pluginRecord($app);
        if ($record === null) {
            return;
        }
        if ($record->state !== PluginState::Broken) {
            $this->registry->transitionState($app, PluginState::Broken, ['last_error_code' => $errorCode]);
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
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, release_id?: ?string, state?: ?string, recovery_required?: bool}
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
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, release_id?: ?string, state?: ?string, recovery_required?: bool}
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
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string, release_id?: ?string, state?: ?string, recovery_required?: bool}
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
            return $this->fail($app, $manifest->version, 'gate', $gateCheck['problems'], $shaOk, $gateCheck['error_code'], $signature['verified']);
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
            $stagedManifestDigest = hash_file('sha256', $staged . '/manifest.json');
            $existingRecords = $lifecycleRegistry !== null ? $lifecycleRegistry->allRecords() : [];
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
                        'package_sha256' => is_string($packageDigest) ? $packageDigest : null,
                        'publisher_key_id' => null,
                        'database_requirements' => is_array($rawManifest['database_requirements'] ?? null) ? $rawManifest['database_requirements'] : [],
                        'migration_namespace' => $this->resolveMigrationNamespace($app, $rawManifest),
                        'manifest_sha256' => is_string($stagedManifestDigest) ? $stagedManifestDigest : '',
                        'last_request_id' => $task?->id,
                        'last_error_code' => null,
                    ]);
                } else {
                    $resume = $previousRecord !== null && $previousRecord->state === PluginState::Enabled
                        ? PluginState::Enabled
                        : PluginState::Disabled;
                    $lifecycleRegistry->transitionState($app, PluginState::Upgrading, [
                        'resume_state' => $resume,
                        'last_request_id' => $task?->id,
                        'last_error_code' => null,
                    ]);
                }
            }

            $stage = 'place';
            if ($kind === 'upgrade' && is_dir($pluginPath)) {
                $journal->setPaths($id, backup: $backup);
                SafeFs::moveGuarded($pluginPath, $backup, [$this->pluginDir], [$this->workDir]);
                $journal->recordFileStep($id, 'backup', $backup, 'committed');
                $journal->mark($id, 'backup');
            }
            SafeFs::moveGuarded($staged, $pluginPath, [$this->workDir], [$this->pluginDir]);
            $digest = is_string($stagedManifestDigest) ? $stagedManifestDigest : hash_file('sha256', $pluginPath . '/manifest.json');
            $journal->recordFileStep($id, 'place', $pluginPath, 'committed', is_string($digest) ? $digest : null);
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
                    ]);
                    $journal->recordMigration($id, $migReceipt);
                    if (!$migReceipt->succeeded) {
                        $unconfirmedResidue = $migReceipt->unconfirmedResidue;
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
                            $lifecycleRegistry->recordOwnership($app, $migReceipt->ownedObjects);
                        }
                        if ($reinstallRetained) {
                            $lifecycleRegistry->markObjectsState($app, OwnershipRecord::STATE_ACTIVE);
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
                $lifecycleRegistry->markObjectsState($app, OwnershipRecord::STATE_ACTIVE);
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
                $activated = $this->assemblyPort->activate($candidate->releaseId, $previousRelease);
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
                    'manifest_sha256' => is_string($digest) ? $digest : '',
                    'package_sha256' => is_string($packageDigest) ? $packageDigest : null,
                    'publisher_key_id' => null,
                    'residue' => null,
                    'last_error_code' => null,
                ]);
            } else {
                $this->registry->recordInstall($app, $app, $manifest->version, is_string($digest) ? $digest : '');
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
            $this->assemblyPort->rollbackTo($previousRelease);
            $this->undoPlace($id, $app, $pluginPath, $registered, $current, $previousRecord, $unconfirmedResidue, $problems);

            $failed = $this->fail(
                $app,
                $manifest->version,
                $stage,
                $problems,
                $shaOk,
                $unconfirmedResidue ? ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED : $errorCode,
                $signature['verified'],
            );
            $failed['recovery_required'] = $unconfirmedResidue;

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
                $this->markPluginBrokenSafely($app, ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED);
            }

            return;
        }

        if (!$this->registry instanceof LifecycleRegistry && !$registered) {
            return;
        }
        try {
            if ($this->registry instanceof LifecycleRegistry) {
                if ($previousRecord !== null) {
                    $this->registry->saveRecord($previousRecord);
                } else {
                    $existing = $this->registry->pluginRecord($app);
                    if ($existing !== null) {
                        $this->registry->transitionState($app, PluginState::Uninstalled, ['last_error_code' => null]);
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
    private function revertRegistry(string $app, string $current, string $pluginPath, array &$problems, ?PluginRecord $previousRecord = null): void
    {
        try {
            if ($this->registry instanceof LifecycleRegistry && $previousRecord !== null) {
                $this->registry->saveRecord($previousRecord);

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

        return 'plugin:' . $app;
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
    private function fail(?string $app, ?string $version, string $stage, array $problems, bool $shaOk, ?string $errorCode = null, bool $sigOk = false): array
    {
        return $this->report('failed', $app, $version, $stage, $problems, $shaOk, $sigOk, false, $errorCode);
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
