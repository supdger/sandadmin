<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

/**
 * L0/L1 生命周期单飞申请凭证。
 * source 与 sand_system_lifecycle_request.source 双库 CHECK 枚举严格一致；
 * 只允许 official/upload/cli/deployment，不另造库约束不认识的 web 值。
 */
final class SingleFlightTicket
{
    /** @var list<string> */
    private const SOURCES = ['official', 'upload', 'cli', 'deployment'];

    /** @var list<string> */
    private const KINDS = [
        'plugin_install',
        'plugin_upgrade',
        'plugin_uninstall',
        'plugin_upgrade_batch',
        'system_upgrade',
        'plugin_enable',
        'plugin_disable',
        'plugin_recover',
        'plugin_purge_offline',
    ];

    /** @var list<string> */
    private const STATES = ['queued', 'running', 'succeeded', 'failed', 'recovering', 'cancelled'];

    public function __construct(
        public readonly string $requestId,
        public readonly string $requestHash,
        public readonly string $source,
        public readonly string $actorRef,
        public readonly bool $idempotentHit = false,
        public readonly string $kind = 'system_upgrade',
        public readonly string $targetCode = 'host',
        public readonly string $state = 'queued',
        public readonly ?string $executorId = null,
        public readonly ?int $fenceToken = null,
    ) {
        if ($requestId === '' || $requestHash === '') {
            throw new \InvalidArgumentException('requestId 与 requestHash 不能为空');
        }
        if (!in_array($source, self::SOURCES, true)) {
            throw new \InvalidArgumentException('不支持的生命周期申请来源：' . $source);
        }
        if ($actorRef === '') {
            throw new \InvalidArgumentException('actorRef 不能为空');
        }
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('不支持的生命周期申请种类：' . $kind);
        }
        if ($targetCode === '' || strlen($targetCode) > 64) {
            throw new \InvalidArgumentException('targetCode 不能为空且不能超过 64 字符');
        }
        if (!in_array($state, self::STATES, true)) {
            throw new \InvalidArgumentException('不支持的生命周期申请状态：' . $state);
        }
        if ($fenceToken !== null && $fenceToken <= 0) {
            throw new \InvalidArgumentException('fenceToken 必须为正整数');
        }
    }
}
