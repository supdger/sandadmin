<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 离线受控清理审批凭据（P0-08 全部 10 条前置核验要素）。
 * 1.0 不向网页开放删表，仅允许离线维护通道携带本审批凭据编排清理。
 */
final readonly class PurgeApproval
{
    /** @param list<string> $confirmedObjects 操作者明确确认的对象名清单 */
    public function __construct(
        public string $confirmApp,
        public string $databaseIdentity,
        public string $recoveryPointRef,
        public string $approvalRef,
        public string $actorRef,
        public array $confirmedObjects,
        public bool $drainedVerified = false,
        public bool $manifestVerified = false,
    ) {
    }
}
