<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Setup;

use Sandadmin\Application\Error\ErrorText;

/** 网页向导与命令行安装器共用的安装互斥锁和完成锁。 */
final class SetupLock
{
    public static function completionPath(string $serverRoot, ?SetupLayout $layout = null): string
    {
        return ($layout ?? SetupLayout::fromServerRoot($serverRoot))->installLockPath();
    }

    public static function completionExists(string $serverRoot, ?SetupLayout $layout = null): bool
    {
        return is_file(self::completionPath($serverRoot, $layout));
    }

    /**
     * 返回已加锁的文件对象；对象离开作用域关闭后系统会释放文件锁。
     * 已有另一个安装在执行时返回 null。
     */
    public static function acquireInstalling(string $serverRoot, ?SetupLayout $layout = null): ?\SplFileObject
    {
        $resolved = $layout ?? SetupLayout::fromServerRoot($serverRoot);
        $runtime = $resolved->runtimeRoot;
        if (!is_dir($runtime) && !@mkdir($runtime, 0775, true) && !is_dir($runtime)) {
            throw new \RuntimeException(ErrorText::detail('setup_runtime_create_failed'));
        }
        try {
            $handle = new \SplFileObject($resolved->installingLockPath(), 'c');
        } catch (\Throwable) {
            throw new \RuntimeException(ErrorText::detail('setup_install_lock_failed'));
        }
        if (!$handle->flock(LOCK_EX | LOCK_NB)) {
            return null;
        }

        return $handle;
    }

    public static function releaseInstalling(\SplFileObject $handle): void
    {
        $handle->flock(LOCK_UN);
    }

    public static function writeCompletion(string $serverRoot, int $userId, ?SetupLayout $layout = null): void
    {
        $payload = json_encode([
            'installed_at' => gmdate('c'),
            'host_version' => '1.0.0',
            'admin_user_id' => $userId,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($payload)) {
            throw new \RuntimeException(ErrorText::detail('setup_lock_encode_failed'));
        }
        SetupEnvironment::writePrivateFile(self::completionPath($serverRoot, $layout), $payload . "\n");
    }
}
