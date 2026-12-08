<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Plugin;

/** 插件命名连接身份：所有者和连接名由内核注册表注入，插件不能自行伪造。 */
final readonly class PluginConnectionIdentity
{
    public function __construct(
        public string $plugin,
        public string $name,
        public string $tablePrefix,
        public int $connectionsPerProcess,
        public string $outbox = 'none',
        public string $auditSink = 'none',
    ) {
        if (preg_match('/^sand-[a-z0-9][a-z0-9-]{0,62}$/', $plugin) !== 1) {
            throw new \InvalidArgumentException('插件所有者名非法');
        }
        if (preg_match('/^[a-z][a-z0-9_]{0,63}$/', $name) !== 1 || in_array($name, ['default', 'pgsql', 'mysql', 'host'], true)) {
            throw new \InvalidArgumentException('插件连接名非法');
        }
        if (preg_match('/^[a-z][a-z0-9_]*_$/', $tablePrefix) !== 1) {
            throw new \InvalidArgumentException('插件表前缀非法');
        }
        if ($connectionsPerProcess < 1) {
            throw new \InvalidArgumentException('插件连接预算非法');
        }
    }

    public function runtimeSupported(): bool
    {
        return $this->outbox === 'none' && $this->auditSink === 'none';
    }
}
