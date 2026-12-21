<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Stream;

/**
 * 受控流式执行会话上下文（P0-13）。
 * 记录插件标识、操作人、授权版本、插件状态版本、装配代次、请求编号与硬截止时间；
 * 绝不持有已撤销的数据库连接或原始连接身份。
 */
final readonly class StreamExecutionContext
{
    public function __construct(
        public ?string $pluginCode,
        public string $actorId,
        public int $authzVersion,
        public int $pluginStateVersion = 0,
        public string $releaseId = '',
        public string $requestId = '',
        public ?float $deadline = null,
    ) {
        if ($pluginCode !== null && preg_match('/^[a-z][a-z0-9\-]{0,63}$/', $pluginCode) !== 1) {
            throw new \InvalidArgumentException('invalid plugin code in stream execution context');
        }
        if ($actorId === '') {
            throw new \InvalidArgumentException('actor id must not be empty');
        }
        if ($pluginStateVersion < 0) {
            throw new \InvalidArgumentException('plugin state version must be non-negative');
        }
        if ($deadline !== null && $deadline <= 0.0) {
            throw new \InvalidArgumentException('stream deadline must be positive');
        }
    }
}
