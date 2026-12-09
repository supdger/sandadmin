<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package\Lifecycle;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleAction;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleEvent;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleException;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleOperation;
use Sandadmin\Module\Package\PluginPackageExecutor;

/**
 * PackageOps 与生命周期编排的接口桥。只承接 install/upgrade/uninstall；
 * enable/disable 不落包文件，由生命周期空操作走状态与钩子。
 */
final class PackageExecutorOperation implements PluginLifecycleOperation
{
    public function __construct(
        private readonly PluginPackageExecutor $executor,
        private readonly PluginLifecycleAction $action,
        private readonly string $zipFile = '',
        private readonly ?string $sha256 = null,
        private readonly ?string $signatureFile = null,
        private readonly bool $allowUnsigned = false,
        private readonly string $dataPolicy = 'keep',
    ) {
        if (!in_array($action, [
            PluginLifecycleAction::Install,
            PluginLifecycleAction::Upgrade,
            PluginLifecycleAction::Uninstall,
        ], true)) {
            throw new \InvalidArgumentException(ErrorText::detail('package_ops_bridge_actions_only'));
        }
        if ($action !== PluginLifecycleAction::Uninstall && $zipFile === '') {
            throw new \InvalidArgumentException(ErrorText::detail('package_ops_package_path_required'));
        }
    }

    public function run(PluginLifecycleEvent $event): void
    {
        $result = match ($this->action) {
            PluginLifecycleAction::Install => $this->executor->install(
                $this->zipFile,
                $this->sha256,
                $this->signatureFile,
                $this->allowUnsigned,
            ),
            PluginLifecycleAction::Upgrade => $this->executor->upgrade(
                $this->zipFile,
                $this->sha256,
                $this->signatureFile,
                $this->allowUnsigned,
            ),
            PluginLifecycleAction::Uninstall => $this->executor->uninstall($event->app, $this->dataPolicy),
            default => throw new \LogicException(ErrorText::detail('lifecycle_action_unsupported')),
        };
        if ($result['result'] === 'ok') {
            return;
        }

        throw new PluginLifecycleException(
            ErrorText::detail('package_ops_execution_failed_prefix') . $result['stage'],
            $result['problems'],
        );
    }

    public function rollback(PluginLifecycleEvent $event, \Throwable $failure): void
    {
        // PackageExecutor 返回失败前已经按 journal 回收文件与登记账本；
        // 这里的回滚契约由钩子回滚和生命周期账本恢复补足，不能重复删文件。
    }
}
