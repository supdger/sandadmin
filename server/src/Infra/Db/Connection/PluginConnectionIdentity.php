<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

use Sandadmin\Module\Package\PluginRegistry;

/**
 * 内核签发后的插件连接身份。插件代码不是调用方自报字符串：
 * 签发时必须经 sand_system_plugin 内核账本确认该插件处于 installed。
 */
final readonly class PluginConnectionIdentity
{
    private function __construct(
        private string $code,
        private PluginRegistry $registry,
    ) {
    }

    public static function issue(PluginRegistry $registry, string $code): self
    {
        if (preg_match('/^[a-z][a-z0-9\-]{0,63}$/', $code) !== 1) {
            throw new ConnectionAccessException("插件标识 {$code} 非法");
        }
        if ($registry->installedVersion($code) === null) {
            throw new ConnectionAccessException("插件 {$code} 未处于内核已安装状态，不能签发连接身份");
        }

        return new self($code, $registry);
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

