<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Stream;

use Sandadmin\Domain\Plugin\PluginKernelIdentity;

/**
 * 受控流式执行会话上下文（P0-13）。
 * 插件流的身份只携带内核统一签发的 PluginKernelIdentity，禁止把操作者、
 * 授权版本、状态版本与装配代次拆散成可由调用方混配的独立输入。
 * 上下文绝不持有已撤销的数据库连接或原始连接身份。
 */
final readonly class StreamExecutionContext
{
    public function __construct(
        public ?PluginKernelIdentity $identity = null,
        public ?float $deadline = null,
    ) {
        if ($deadline !== null && $deadline <= 0.0) {
            throw new \InvalidArgumentException('stream deadline must be positive');
        }
    }

    public static function forPlugin(PluginKernelIdentity $identity, ?float $deadline = null): self
    {
        return new self($identity, $deadline);
    }

    public function pluginCode(): ?string
    {
        return $this->identity?->pluginCode;
    }
}
