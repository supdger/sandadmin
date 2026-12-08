<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package\Lifecycle;

use Sandadmin\Contract\KernelApi\KernelApiVersion;
use Sandadmin\Domain\Plugin\Ecosystem\SandPluginManifestValidator;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleAction;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleEvent;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleException;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleOperation;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecyclePhase;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleRecord;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleState;
use Sandadmin\Domain\Plugin\Lifecycle\PluginStateMachine;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleStore;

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
        $this->assertVersion($version, '安装版本');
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
        $this->assertVersion($targetVersion, '升级目标版本');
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
                throw new \LogicException('升级动作缺少目标版本');
            }
            if ($original->version !== null
                && KernelApiVersion::compare($targetVersion, $original->version) <= 0) {
                throw new PluginLifecycleException('插件升级目标版本必须高于当前版本', [
                    '插件 ' . $app . ' 当前版本 ' . $original->version . '，目标版本 ' . $targetVersion,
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
                '插件 ' . $app . ' 的 ' . $action->value . ' 被钩子拒绝',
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
                throw new PluginLifecycleException('插件后置钩子执行失败', $afterReport->messages());
            }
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
                $before,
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
            throw new PluginLifecycleException('插件 ' . $app . ' 缺少升级回滚元数据，不能恢复');
        }
        $stableState = $this->machine->rollbackUpgrade($record->state, $record->rollbackState);
        $failure = new PluginLifecycleException('插件升级中断，进入恢复回滚');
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
                $problems[] = '操作回滚失败：' . $rollbackFailure->getMessage();
            }
        }
        foreach ($this->dispatcher->rollback($event)->messages() as $message) {
            $problems[] = '钩子回滚失败：' . $message;
        }
        $this->store->save(new PluginLifecycleRecord($orgKey, $app, $stableState, $record->rollbackVersion));
        if ($problems !== []) {
            throw new PluginLifecycleException('插件 ' . $app . ' 的升级恢复已落账，但回滚收尾存在失败', $problems);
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
                throw new PluginLifecycleException('插件 ' . $app . ' 缺少当前版本，不能升级');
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
        PluginLifecycleEvent $runEvent,
        \Throwable $failure,
    ): never {
        $problems = ['操作失败：' . $failure->getMessage()];
        if ($failure instanceof PluginLifecycleException) {
            foreach ($failure->problems() as $problem) {
                $problems[] = $problem;
            }
        }
        $rollback = $this->rollbackEvent($orgKey, $app, $action, $settledState, $original, $targetVersion);
        if ($operationRan) {
            try {
                $operation->rollback($runEvent, $failure);
            } catch (\Throwable $rollbackFailure) {
                $problems[] = '操作回滚失败：' . $rollbackFailure->getMessage();
            }
        }
        foreach ($this->dispatcher->rollback($rollback)->messages() as $message) {
            $problems[] = '钩子回滚失败：' . $message;
        }
        try {
            if ($wasAbsent) {
                $this->store->delete($orgKey, $app);
            } else {
                $this->store->save($original);
            }
        } catch (\Throwable $storeFailure) {
            $problems[] = '账本恢复失败：' . $storeFailure->getMessage();
        }

        throw new PluginLifecycleException(
            '插件 ' . $app . ' 的 ' . $action->value . ' 失败，已按回滚契约收尾',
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
            throw new \InvalidArgumentException('组织隔离键非法：' . $orgKey);
        }
        if (!SandPluginManifestValidator::validApp($app)) {
            throw new \InvalidArgumentException('插件标识非法：' . $app);
        }
    }

    private function assertVersion(string $version, string $label): void
    {
        if (!KernelApiVersion::isSemver($version)) {
            throw new \InvalidArgumentException($label . '必须是严格语义化版本：' . $version);
        }
    }
}
