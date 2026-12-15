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
use Sandadmin\Infra\File\SafeFs;
use Sandadmin\Module\Package\PackageBackupAware;
use Sandadmin\Module\Package\PluginPackageExecutor;
use Sandadmin\Module\Package\PluginPackageRollback;

/**
 * PackageOps 与生命周期编排的接口桥。只承接 install/upgrade/uninstall；
 * enable/disable 不落包文件，由生命周期空操作走状态与钩子。
 */
final class PackageExecutorOperation implements PluginLifecycleOperation
{
    private ?string $snapshotPath = null;

    private bool $snapshotExisted = false;

    private ?int $snapshotDevice = null;

    private ?int $snapshotInode = null;

    private bool $operationCompleted = false;

    private ?string $retainedBackupPath = null;

    /** @var array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string}|null */
    private ?array $lastResult = null;

    public function __construct(
        private readonly PluginPackageExecutor $executor,
        private readonly PluginLifecycleAction $action,
        private readonly string $zipFile = '',
        private readonly ?string $sha256 = null,
        private readonly ?string $signatureFile = null,
        private readonly bool $allowUnsigned = false,
        private readonly string $dataPolicy = 'keep',
        private readonly ?string $pluginDir = null,
        private readonly ?string $workDir = null,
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
        $this->prepareSnapshot($event->app);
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
                true,
            ),
            PluginLifecycleAction::Uninstall => $this->executor->uninstall($event->app, $this->dataPolicy, true),
            default => throw new \LogicException(ErrorText::detail('lifecycle_action_unsupported')),
        };
        $this->lastResult = $result;
        $this->operationCompleted = $result['result'] === 'ok';
        if ($result['result'] === 'ok') {
            if ($this->executor instanceof PackageBackupAware) {
                $this->retainedBackupPath = $this->executor->retainedBackupPath();
            }
            return;
        }

        throw new PluginLifecycleException(
            ErrorText::detail('package_ops_execution_failed_prefix') . $result['stage'],
            $result['problems'],
        );
    }

    /** @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string}|null */
    public function lastResult(): ?array
    {
        return $this->lastResult;
    }

    public function rollback(PluginLifecycleEvent $event, \Throwable $failure): void
    {
        if ($this->snapshotPath === null || $this->pluginDir === null || $this->workDir === null) {
            return;
        }
        $stage = $this->lastResult['stage'] ?? '';
        $executorChangedFiles = $this->operationCompleted || in_array($stage, ['remove', 'place', 'register', 'collect'], true);
        if ($executorChangedFiles) {
            $target = $this->pluginDir . '/' . $event->app;
            if (!$this->operationCompleted && $this->targetIsOriginal($target)) {
                // 执行器内部回滚已经把原备份改名复位；再套快照会换掉原目录，
                // 丢失原属主、属组与 inode。
                if (is_dir($this->snapshotPath)) {
                    SafeFs::removeTreeGuarded($this->snapshotPath, [$this->workDir]);
                }
            } else {
                if (is_dir($target)) {
                    SafeFs::removeTreeGuarded($target, [$this->pluginDir]);
                }
                $restoredFromBackup = false;
                if ($this->operationCompleted
                    && $this->retainedBackupPath !== null
                    && is_dir($this->retainedBackupPath)) {
                    try {
                        SafeFs::moveGuarded($this->retainedBackupPath, $target, [$this->workDir], [$this->pluginDir]);
                        $restoredFromBackup = true;
                    } catch (\Throwable $backupFailure) {
                        error_log('插件原备份恢复失败，改用生命周期快照：' . $backupFailure->getMessage());
                        $restoredFromBackup = false;
                    }
                }
                if (!$restoredFromBackup) {
                    if ($this->snapshotExisted && is_dir($this->snapshotPath)) {
                        SafeFs::moveGuarded($this->snapshotPath, $target, [$this->workDir], [$this->pluginDir]);
                    } elseif (is_dir($this->snapshotPath)) {
                        SafeFs::removeTreeGuarded($this->snapshotPath, [$this->workDir]);
                    }
                } elseif (is_dir($this->snapshotPath)) {
                    SafeFs::removeTreeGuarded($this->snapshotPath, [$this->workDir]);
                }
            }
        } elseif (is_dir($this->snapshotPath)) {
            SafeFs::removeTreeGuarded($this->snapshotPath, [$this->workDir]);
        }
        try {
            if ($executorChangedFiles && $this->executor instanceof PluginPackageRollback) {
                $this->executor->rollbackSuccessfulAction($event->app, $event->version);
            }
        } finally {
            $this->clearSnapshot();
        }
    }

    public function commit(PluginLifecycleEvent $event): void
    {
        if ($this->retainedBackupPath !== null && $this->workDir !== null && is_dir($this->retainedBackupPath)) {
            try {
                SafeFs::removeTreeGuarded($this->retainedBackupPath, [$this->workDir]);
            } catch (\Throwable $error) {
                error_log('插件生命周期备份清理失败：' . $error->getMessage());
            }
        }
        $this->retainedBackupPath = null;
        if ($this->snapshotPath !== null && $this->workDir !== null && is_dir($this->snapshotPath)) {
            try {
                SafeFs::removeTreeGuarded($this->snapshotPath, [$this->workDir]);
            } catch (\Throwable $error) {
                error_log('插件生命周期回滚快照清理失败：' . $error->getMessage());
            }
        }
        $this->clearSnapshot();
    }

    private function targetIsOriginal(string $target): bool
    {
        if (!$this->snapshotExisted || $this->snapshotDevice === null || $this->snapshotInode === null || !is_dir($target)) {
            return false;
        }
        $stat = stat($target);
        if (!is_array($stat)) {
            return false;
        }

        return $stat['dev'] === $this->snapshotDevice && $stat['ino'] === $this->snapshotInode;
    }

    private function prepareSnapshot(string $app): void
    {
        $this->clearSnapshot();
        if ($this->pluginDir === null || $this->workDir === null) {
            return;
        }
        $target = $this->pluginDir . '/' . $app;
        if (!is_dir($this->workDir) && !mkdir($this->workDir, 0700, true) && !is_dir($this->workDir)) {
            throw new \RuntimeException(ErrorText::detail('plugin_lifecycle_work_dir_create_failed_prefix') . $this->workDir);
        }
        $this->snapshotExisted = is_dir($target);
        $this->snapshotPath = $this->workDir . '/lifecycle-rollback-' . $app . '-' . bin2hex(random_bytes(6));
        if (!$this->snapshotExisted) {
            return;
        }
        $stat = stat($target);
        if (is_array($stat)) {
            $this->snapshotDevice = $stat['dev'];
            $this->snapshotInode = $stat['ino'];
        }
        try {
            $this->copyTree($target, $this->snapshotPath);
        } catch (\Throwable $error) {
            if (is_dir($this->snapshotPath)) {
                SafeFs::removeTreeGuarded($this->snapshotPath, [$this->workDir]);
            }
            $this->clearSnapshot();
            throw $error;
        }
    }

    private function copyTree(string $source, string $target): void
    {
        $root = realpath($source);
        if (!is_string($root) || !is_dir($root)) {
            throw new \RuntimeException(ErrorText::detail('plugin_directory_unreadable_prefix') . $source);
        }
        if (!mkdir($target, 0700, true) && !is_dir($target)) {
            throw new \RuntimeException(ErrorText::detail('plugin_snapshot_dir_create_failed_prefix') . $target);
        }
        /** @var array<string, int> $directoryModes */
        $directoryModes = [];
        $rootMode = fileperms($root);
        if (is_int($rootMode)) {
            $directoryModes[$target] = $rootMode & 0777;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            $path = $item->getPathname();
            if ($item->isLink()) {
                throw new \RuntimeException(ErrorText::detail('plugin_snapshot_symlink_forbidden_prefix') . $path);
            }
            $relative = substr($path, strlen($root) + 1);
            $destination = $target . '/' . $relative;
            if ($item->isDir()) {
                if (!mkdir($destination, 0700, true) && !is_dir($destination)) {
                    throw new \RuntimeException(ErrorText::detail('plugin_snapshot_subdir_create_failed_prefix') . $destination);
                }
                $mode = fileperms($path);
                if (is_int($mode)) {
                    $directoryModes[$destination] = $mode & 0777;
                }
                continue;
            }
            if (!$item->isFile()) {
                throw new \RuntimeException(ErrorText::detail('plugin_snapshot_special_file_forbidden_prefix') . $path);
            }
            $parent = dirname($destination);
            if (!is_dir($parent) && !mkdir($parent, 0700, true) && !is_dir($parent)) {
                throw new \RuntimeException(ErrorText::detail('plugin_snapshot_subdir_create_failed_prefix') . $parent);
            }
            if (!copy($path, $destination)) {
                throw new \RuntimeException(ErrorText::detail('plugin_snapshot_copy_failed_prefix') . $path);
            }
            $mode = fileperms($path);
            if (is_int($mode)) {
                chmod($destination, $mode & 0777);
            }
        }
        foreach (array_reverse($directoryModes, true) as $directory => $mode) {
            chmod($directory, $mode);
        }
    }

    private function clearSnapshot(): void
    {
        $this->snapshotPath = null;
        $this->snapshotExisted = false;
        $this->snapshotDevice = null;
        $this->snapshotInode = null;
    }
}
