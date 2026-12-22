<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin;

/** 宿主受控审计摘要查询接口（controlled_service），替代插件直查 sand_system_audit_log。 */
interface HostAuditSummaryQueryInterface
{
    public const CAPABILITY_GLOBAL_READ = 'host.audit_summary.global_read';

    /**
     * @return array{
     *     hours: int,
     *     total_count: int,
     *     failed_count: int,
     *     top_actions: list<array{action: string, count: int}>,
     *     items: list<array{id: string, actor_name: string, module: string, action: string, action_text: string, succeeded: bool, create_time: string}>
     * }
     */
    public function summary(PluginTrustedIdentityInterface $identity, string $capability, int $hours = 24, int $limit = 10): array;
}
