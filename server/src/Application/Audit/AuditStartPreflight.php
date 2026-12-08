<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Audit;

/**
 * Web 启动前置检查：必须在 master fork worker 前拒绝非法安全配置；
 * stop/status/connections 只是运维信号命令，不能因为配置坏掉而失去停机手段。
 * 调用点放在 config/audit.php 而不是 start.php：Composer 安装会按 webman 骨架
 * 覆盖 start.php/windows.php，配置文件才是仓库内持久入口。
 */
final class AuditStartPreflight
{
    private const SERVICE_COMMANDS = ['start', 'restart', 'stop', 'status', 'reload', 'connections'];

    /** 只拦截 web 服务启动入口；任务 CLI、webman 非服务命令与测试进程不校验未使用的审计配置。 */
    public static function assertCurrentEntry(mixed $auditConfig): void
    {
        $argv = $_SERVER['argv'] ?? [];
        if (!is_array($argv)) {
            return;
        }
        $script = isset($argv[0]) && is_string($argv[0]) ? basename($argv[0]) : '';
        $command = isset($argv[1]) && is_string($argv[1]) ? strtolower($argv[1]) : null;
        $isWebEntry = in_array($script, ['webman', 'webman.phar', 'webman.bin', 'start.php', 'windows.php'], true);
        $isServiceCommand = $isWebEntry && is_string($command) && in_array($command, self::SERVICE_COMMANDS, true);
        $isStartFile = in_array($script, ['start.php', 'windows.php'], true);
        if (!$isServiceCommand && !($isStartFile && $command === null)) {
            return;
        }
        self::assertWebCommand([$script, $command ?? 'start'], $auditConfig);
    }

    /** @param array<array-key, mixed> $argv */
    public static function assertWebCommand(array $argv, mixed $auditConfig): void
    {
        $command = isset($argv[1]) && is_string($argv[1]) ? strtolower($argv[1]) : 'start';
        if (in_array($command, ['stop', 'status', 'connections'], true)) {
            return;
        }
        if (!is_array($auditConfig)) {
            throw new \InvalidArgumentException('审计配置必须返回数组');
        }
        AuditConfig::fromArray($auditConfig, AuditConfig::isProductionEnvironment());
    }
}
