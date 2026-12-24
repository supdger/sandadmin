<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Bootstrap;

use Sandadmin\Module\Setup\SetupService;
use Sandadmin\Module\Setup\SetupToken;

/**
 * 在 start 命令真正进入 daemon 前提示首次安装令牌。
 * worker 内 SetupTokenGuard 仍会复用同一令牌；这里只解决 daemon 启动后终端看不到令牌的问题。
 */
final class SetupStartNotice
{
    /**
     * @param list<string> $argv
     * @return list<string>
     */
    public static function linesIfFresh(string $serverRoot, array $argv): array
    {
        if (($argv[1] ?? '') !== 'start') {
            return [];
        }
        $root = rtrim($serverRoot, '/\\');
        $setup = new SetupService($root);
        if ($setup->hasInstallLock() || $setup->hasExistingConfig()) {
            return [];
        }
        $token = SetupToken::ensure($root);

        return [
            '[sandadmin] 系统还没安装。浏览器打开 http://127.0.0.1:8791/install',
            '[sandadmin] 首次安装令牌（粘贴到安装页，装完自动作废）：' . $token,
            '[sandadmin] 令牌也保存在 server/runtime/setup.token；不要发给其他人。',
        ];
    }

    /** @param list<string> $argv */
    public static function emitIfFresh(string $serverRoot, array $argv): void
    {
        foreach (self::linesIfFresh($serverRoot, $argv) as $line) {
            echo $line, PHP_EOL;
        }
    }
}
