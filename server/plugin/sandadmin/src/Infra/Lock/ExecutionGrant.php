<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

/**
 * 生命周期执行权许可：绑定 L0/L1 单飞凭证与 L2 租约续租器。
 */
final class ExecutionGrant
{
    public function __construct(
        public readonly SingleFlightTicket $ticket,
        public readonly LeaseRenewer $renewer,
    ) {
    }

    public function lease(): DatabaseLease
    {
        return $this->renewer->lease();
    }

    public function fenceToken(): int
    {
        return $this->renewer->lease()->fenceToken();
    }
}
