<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package\Lifecycle;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\KernelApi\KernelApiVersion;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleAction;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleEvent;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleException;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleOperation;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecyclePhase;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleRecord;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleState;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleStore;
use Sandadmin\Domain\Plugin\Lifecycle\PluginUpgradeReconciler;
use Sandadmin\Domain\Plugin\Lifecycle\PluginStateMachine;

/**
 * 生命周期编排器：状态机严格跳转 + 前后钩子 + 操作失败回滚。
 * 账本按 orgKey + app 隔离；钩子异常由分发器隔离成报告，操作异常在这里
 * 统一触发操作回滚、钩子回滚与账本恢复，单个插件不能拖垮常驻进程。
 */
final class PluginLifecycleService
{
    public function __construct(
        private readonly PluginLifecycleStore $store,
        private readonly PluginHookDispatcher $dispatcher,
        private readonly PluginStateMachine $machine = new PluginStateMachine(),
    ) {
    }

    public function install(
        string $orgKey,
        string $app,
        string $version,
        PluginLifecycleOperation $operation,
    ): void {
        $this->assertVersion($version, ErrorText::detail('install_version'));
        $this->execute($orgKey, $app, PluginLifecycleAction::Install, $version, $operation);
    }

    public function enable(string $orgKey, string $app, ?PluginLifecycleOperation $operation = null): void
    {
        $this->execute($orgKey, $app, PluginLifecycleAction::Enable, null, $operation ?? new EmptyLifecycleOperation());
    }

    public function disable(string $orgKey, string $app, ?PluginLifecycleOperation $operation = null): void
    {
        $this->execute($orgKey, $app, PluginLifecycleAction::Disable, null, $operation ?? new EmptyLifecycleOperation());
    }

    public function upgrade(
        string $orgKey,
        string $app,
        string $targetVersion,
        PluginLifecycleOperation $operation,
    ): void {
        $this->assertVersion($targetVersion, ErrorText::detail('upgrade_target_version'));
        $this->execute($orgKey, $app, PluginLifecycleAction::Upgrade, $targetVersion, $operation);
    }

    public function uninstall(string $orgKey, string $app, ?PluginLifecycleOperation $operation = null): void
    {
        $this->execute($orgKey, $app, PluginLifecycleAction::Uninstall, null, $operation ?? new EmptyLifecycleOperation());
    }

    /**
     * 升级中断后的显式恢复：只接受 upgrading 账本，按账本里的稳定态与版本回滚。
     * 调用方应传入原升级同一个操作对象；钩子回滚失败不拖垮常驻进程，汇总成异常。
     */
    public function rollbackUpgrade(string $orgKey, string $app, ?PluginLifecycleOperation $operation = null): void
    {
        $this->assertScope($orgKey, $app);
        $this->store->acquire($orgKey, $app);
        try {
            $this->rollbackUpgradeExclusive($orgKey, $app, $operation);
        } finally {
            $this->store->release($orgKey, $app);
        }
    }

    /**
     * 崩溃恢复专用的升级收尾：文件/安装账本修正在同一把生命周期锁内先执行；
     * 中断包操作回旧版，已完整落盘的包操作向前收尾。文件修正失败时账本保持
     * upgrading，下一次 recover 继续重试，不把中断现场误判成已完成升级。
     *
     * @return list<string>
     */
    public function recoverUpgrade(string $orgKey, string $app, PluginUpgradeReconciler $reconciler): array
    {
        $this->assertScope($orgKey, $app);
        $this->store->acquire($orgKey, $app);
        try {
            $record = $this->store->find($orgKey, $app);
            if (!$record instanceof PluginLifecycleRecord || $record->state !== PluginLifecycleState::Upgrading) {
                return [];
            }
            $recovery = $reconciler->reconcile($record);
            if ($recovery->packageCompleted) {
                if ($record->rollbackState === null || $record->targetVersion === null) {
                    throw new PluginLifecycleException(ErrorText::detail('plugin_prefix') . $app . ErrorText::detail('upgrade_rollback_metadata_missing_suffix'));
                }
                $stableState = $this->machine->finishUpgrade($record->state, $record->rollbackState);
                $this->store->save(new PluginLifecycleRecord($orgKey, $app, $stableState, $record->targetVersion));

                return $recovery->notes;
            }
            $this->rollbackUpgradeExclusive($orgKey, $app, null);

            return $recovery->notes;
        } finally {
            $this->store->release($orgKey, $app);
        }
    }

    public function record(string $orgKey, string $app): PluginLifecycleRecord
    {
        $this->assertScope($orgKey, $app);

        return $this->store->find($orgKey, $app) ?? PluginLifecycleRecord::uninstalled($orgKey, $app);
    }

    private function execute(
        string $orgKey,
        string $app,
        PluginLifecycleAction $action,
        ?string $targetVersion,
        PluginLifecycleOperation $operation,
    ): void {
        $this->assertScope($orgKey, $app);
        $this->store->acquire($orgKey, $app);
        try {
            $this->executeExclusive($orgKey, $app, $action, $targetVersion, $operation);
        } finally {
            $this->store->release($orgKey, $app);
        }
    }

    private function executeExclusive(
        string $orgKey,
        string $app,
        PluginLifecycleAction $action,
        ?string $targetVersion,
        PluginLifecycleOperation $operation,
    ): void {
        $stored = $this->store->find($orgKey, $app);
        $original = $stored ?? PluginLifecycleRecord::uninstalled($orgKey, $app);
        if ($action === PluginLifecycleAction::Upgrade) {
            if ($targetVersion === null) {
                throw new \LogicException(ErrorText::detail('upgrade_target_version_missing'));
            }
            if ($original->version !== null
                && KernelApiVersion::compare($targetVersion, $original->version) <= 0) {
                throw new PluginLifecycleException(ErrorText::detail('plugin_upgrade_target_must_exceed_current'), [
                    ErrorText::detail('plugin_prefix') . $app . ErrorText::detail('current_version_infix') . $original->version . ErrorText::detail('target_version_infix') . $targetVersion,
                ]);
            }
        }
        $nextState = $this->nextState($action, $original->state);
        $settledState = $action === PluginLifecycleAction::Upgrade ? $original->state : $nextState;

        $before = new PluginLifecycleEvent(
            $orgKey,
            $app,
            $action,
            PluginLifecyclePhase::Before,
            $original->state,
            $settledState,
            $original->version,
            $targetVersion,
        );
        $beforeReport = $this->dispatcher->dispatch($before);
        if (!$beforeReport->ok()) {
            $rollback = $this->rollbackEvent($orgKey, $app, $action, $settledState, $original, $targetVersion);
            $hookReport = $this->dispatcher->rollback($rollback);
            throw new PluginLifecycleException(
                ErrorText::detail('plugin_prefix') . $app . ErrorText::detail('of_infix') . $action->value . ErrorText::detail('rejected_by_hook_suffix'),
                array_merge($beforeReport->messages(), $hookReport->messages()),
            );
        }

        $working = $this->workingRecord($orgKey, $app, $action, $original, $nextState, $targetVersion);
        $settledRecord = $working;
        $operationRan = false;
        try {
            $this->store->save($working);
            $operationRan = true;
            $operation->run($before);
            if ($action === PluginLifecycleAction::Upgrade) {
                $rollbackState = $working->rollbackState ?? $original->state;
                $stableState = $this->machine->finishUpgrade($working->state, $rollbackState);
                $settledRecord = new PluginLifecycleRecord($orgKey, $app, $stableState, $targetVersion);
                $this->store->save($settledRecord);
            }
            $after = new PluginLifecycleEvent(
                $orgKey,
                $app,
                $action,
                PluginLifecyclePhase::After,
                $original->state,
                $settledRecord->state,
                $settledRecord->version,
                $targetVersion,
            );
            $afterReport = $this->dispatcher->dispatch($after);
            if (!$afterReport->ok()) {
                throw new PluginLifecycleException(ErrorText::detail('plugin_post_hook_failed'), $afterReport->messages());
            }
            $operation->commit($after);
        } catch (\Throwable $failure) {
            $this->restoreFailure(
                $orgKey,
                $app,
                $action,
                $original,
                $stored === null,
                $settledState,
                $targetVersion,
                $operation,
                $operationRan,
                $failure,
            );
        }

        if ($action === PluginLifecycleAction::Uninstall) {
            $this->dispatcher->purgePlugin($orgKey, $app);
        }
    }

    private function rollbackUpgradeExclusive(string $orgKey, string $app, ?PluginLifecycleOperation $operation): void
    {
        $record = $this->store->find($orgKey, $app) ?? PluginLifecycleRecord::uninstalled($orgKey, $app);
        $this->machine->assertUpgrading($record->state);
        if ($record->rollbackState === null || $record->rollbackVersion === null) {
            throw new PluginLifecycleException(ErrorText::detail('plugin_prefix') . $app . ErrorText::detail('upgrade_rollback_metadata_missing_suffix'));
        }
        $stableState = $this->machine->rollbackUpgrade($record->state, $record->rollbackState);
        $failure = new PluginLifecycleException(ErrorText::detail('plugin_upgrade_interrupted_recovery_started'));
        $event = new PluginLifecycleEvent(
            $orgKey,
            $app,
            PluginLifecycleAction::Upgrade,
            PluginLifecyclePhase::Rollback,
            $record->state,
            $stableState,
            $record->rollbackVersion,
            $record->targetVersion,
        );
        $problems = [];
        if ($operation !== null) {
            try {
                $operation->rollback($event, $failure);
            } catch (\Throwable $rollbackFailure) {
                $problems[] = ErrorText::detail('operation_rollback_failed_prefix') . $rollbackFailure->getMessage();
            }
        }
        foreach ($this->dispatcher->rollback($event)->messages() as $message) {
            $problems[] = ErrorText::detail('hook_rollback_failed_prefix') . $message;
        }
        $this->store->save(new PluginLifecycleRecord($orgKey, $app, $stableState, $record->rollbackVersion));
        if ($problems !== []) {
            throw new PluginLifecycleException(ErrorText::detail('plugin_prefix') . $app . ErrorText::detail('upgrade_recovery_recorded_but_cleanup_failed_suffix'), $problems);
        }
    }

    private function nextState(PluginLifecycleAction $action, PluginLifecycleState $state): PluginLifecycleState
    {
        return match ($action) {
            PluginLifecycleAction::Install => $this->machine->install($state),
            PluginLifecycleAction::Enable => $this->machine->enable($state),
            PluginLifecycleAction::Disable => $this->machine->disable($state),
            PluginLifecycleAction::Upgrade => $this->machine->beginUpgrade($state),
            PluginLifecycleAction::Uninstall => $this->machine->uninstall($state),
        };
    }

    private function settledVersion(PluginLifecycleAction $action, ?string $version, ?string $targetVersion): ?string
    {
        return match ($action) {
            PluginLifecycleAction::Install, PluginLifecycleAction::Upgrade => $targetVersion,
            PluginLifecycleAction::Enable, PluginLifecycleAction::Disable => $version,
            PluginLifecycleAction::Uninstall => null,
        };
    }

    private function workingRecord(
        string $orgKey,
        string $app,
        PluginLifecycleAction $action,
        PluginLifecycleRecord $original,
        PluginLifecycleState $nextState,
        ?string $targetVersion,
    ): PluginLifecycleRecord {
        if ($action === PluginLifecycleAction::Upgrade) {
            if ($original->version === null) {
                throw new PluginLifecycleException(ErrorText::detail('plugin_prefix') . $app . ErrorText::detail('current_version_missing_upgrade_forbidden_suffix'));
            }

            return new PluginLifecycleRecord(
                $orgKey,
                $app,
                $nextState,
                $original->version,
                $targetVersion,
                $original->state,
                $original->version,
            );
        }

        return new PluginLifecycleRecord(
            $orgKey,
            $app,
            $nextState,
            $this->settledVersion($action, $original->version, $targetVersion),
        );
    }

    /** 操作或后置钩子失败后，按操作回滚 → 钩子回滚 → 账本恢复顺序收尾。 */
    private function restoreFailure(
        string $orgKey,
        string $app,
        PluginLifecycleAction $action,
        PluginLifecycleRecord $original,
        bool $wasAbsent,
        PluginLifecycleState $settledState,
        ?string $targetVersion,
        PluginLifecycleOperation $operation,
        bool $operationRan,
        \Throwable $failure,
    ): never {
        $problems = [ErrorText::detail('operation_failed_prefix') . $failure->getMessage()];
        if ($failure instanceof PluginLifecycleException) {
            foreach ($failure->problems() as $problem) {
                $problems[] = $problem;
            }
        }
        $rollback = $this->rollbackEvent($orgKey, $app, $action, $settledState, $original, $targetVersion);
        if ($operationRan) {
            try {
                $operation->rollback($rollback, $failure);
            } catch (\Throwable $rollbackFailure) {
                $problems[] = ErrorText::detail('operation_rollback_failed_prefix') . $rollbackFailure->getMessage();
            }
        }
        foreach ($this->dispatcher->rollback($rollback)->messages() as $message) {
            $problems[] = ErrorText::detail('hook_rollback_failed_prefix') . $message;
        }
        try {
            if ($wasAbsent) {
                $this->store->delete($orgKey, $app);
            } else {
                $this->store->save($original);
            }
        } catch (\Throwable $storeFailure) {
            $problems[] = ErrorText::detail('ledger_recovery_failed_prefix') . $storeFailure->getMessage();
        }

        throw new PluginLifecycleException(
            ErrorText::detail('plugin_prefix') . $app . ErrorText::detail('of_infix') . $action->value . ErrorText::detail('failed_rollback_completed_suffix'),
            $problems,
            $failure,
        );
    }

    private function rollbackEvent(
        string $orgKey,
        string $app,
        PluginLifecycleAction $action,
        PluginLifecycleState $fromState,
        PluginLifecycleRecord $original,
        ?string $targetVersion,
    ): PluginLifecycleEvent {
        return new PluginLifecycleEvent(
            $orgKey,
            $app,
            $action,
            PluginLifecyclePhase::Rollback,
            $fromState,
            $original->state,
            $original->version,
            $targetVersion,
        );
    }

    private function assertScope(string $orgKey, string $app): void
    {
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $orgKey) !== 1) {
            throw new \InvalidArgumentException(ErrorText::detail('org_scope_key_invalid_prefix') . $orgKey);
        }
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $app) !== 1) {
            throw new \InvalidArgumentException(ErrorText::detail('plugin_key_invalid_prefix') . $app);
        }
    }

    private function assertVersion(string $version, string $label): void
    {
        if (!KernelApiVersion::isSemver($version)) {
            throw new \InvalidArgumentException($label . ErrorText::detail('strict_semver_required_prefix') . $version);
        }
    }
}
