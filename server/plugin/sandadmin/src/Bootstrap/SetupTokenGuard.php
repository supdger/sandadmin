<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Bootstrap;

use Sandadmin\Module\Setup\SetupService;
use Sandadmin\Module\Setup\SetupToken;
use Webman\Bootstrap;

/**
 * 首次未安装启动时生成一次性网页安装令牌（server/runtime/setup.token，0600）并打印到终端；
 * 已安装实例启动时自动清理任何残留令牌。
 */
final class SetupTokenGuard implements Bootstrap
{
    public static function start(mixed $worker, ?string $serverRoot = null, ?SetupService $setupService = null): void
    {
        if ($worker === null) {
            return;
        }
        $root = $serverRoot ?? dirname(__DIR__, 4);
        $setup = $setupService ?? new SetupService($root);
        if ($setup->hasInstallLock()) {
            SetupToken::destroy($root);

            return;
        }
        if ($setup->hasExistingConfig()) {
            $status = $setup->status();
            if ($status['admin_exists'] === true) {
                SetupToken::destroy($root);

                return;
            }
            if ($status['admin_exists'] === null) {
                // 已有配置但数据库暂不可达：fail-closed，保留既有恢复令牌但不新签令牌。
                return;
            }
        }
        try {
            $token = SetupToken::ensure($root);
            if (self::shouldAnnounce($worker)) {
                Stderr::write(
                    '[sandadmin] 检测到系统尚未安装，已生成一次性网页安装令牌（写入 server/runtime/setup.token，装完自动销毁）：'
                    . $token
                    . PHP_EOL,
                );
            }
        } catch (\Throwable $error) {
            Stderr::write('[sandadmin] 生成一次性安装令牌失败：' . $error->getMessage() . PHP_EOL);
        }
    }

    private static function shouldAnnounce(mixed $worker): bool
    {
        $vars = is_object($worker) ? get_object_vars($worker) : (is_array($worker) ? $worker : []);
        $id = $vars['id'] ?? 0;

        return !is_int($id) || $id === 0;
    }
}
