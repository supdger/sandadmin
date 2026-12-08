<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Audit;

use Dotenv\Dotenv;

/**
 * Web 启动前置检查：必须在 master fork worker 前拒绝非法安全配置；
 * stop/status/connections 只是运维信号命令，不能因为配置坏掉而失去停机手段。
 */
final class AuditStartPreflight
{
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

    public static function loadEnvironment(string $serverRoot): void
    {
        $file = $serverRoot . DIRECTORY_SEPARATOR . '.env';
        if (!class_exists(Dotenv::class) || !is_file($file)) {
            return;
        }
        Dotenv::createUnsafeImmutable($serverRoot)->load();
    }
}
