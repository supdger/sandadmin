<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

use Sandadmin\Module\Package\PluginRegistry;

/**
 * 内核在插件执行入口注入的连接身份。对象由内核在插件执行入口签发并注入，leave() 后自动失效；
 * 注册表每次取用都复核身份有效且插件仍处于内核 installed 状态。
 */
final class PluginConnectionIdentity
{
    private readonly PluginConnectionIdentityState $state;

    private function __construct(
        private readonly string $code,
        private readonly PluginRegistry $registry,
    ) {
        $this->state = new PluginConnectionIdentityState();
    }

    /** 内核进入插件执行时签发身份；插件代码只接收该对象，不能自报插件名。 */
    public static function begin(PluginRegistry $registry, string $code): self
    {
        if (preg_match('/^[a-z][a-z0-9\-]{0,63}$/', $code) !== 1) {
            throw new ConnectionAccessException("插件标识 {$code} 非法");
        }
        if ($registry->installedVersion($code) === null) {
            throw new ConnectionAccessException("插件 {$code} 未处于内核已安装状态，不能签发连接身份");
        }

        return new self($code, $registry);
    }

    /** 内核退出插件执行时吊销身份；重复退出明确失败。 */
    public static function leave(self $identity): void
    {
        if (!$identity->state->isActive()) {
            throw new ConnectionAccessException('插件连接身份重复退出');
        }
        $identity->state->revoke();
    }

    public function isCurrentExecution(): bool
    {
        return $this->state->isActive();
    }

    public function isInstalled(): bool
    {
        return $this->registry->installedVersion($this->code) !== null;
    }

    public function code(): string
    {
        return $this->code;
    }
}
