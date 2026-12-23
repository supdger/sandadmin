<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

/**
 * L0/L1 申请登记结果：新 winner 持有执行授权；幂等重放只返回原申请凭证，
 * 绝不再次领取生命周期执行租约。
 */
final class LifecycleClaim
{
    private function __construct(
        public readonly SingleFlightTicket $ticket,
        public readonly ?ExecutionGrant $executionGrant,
    ) {
    }

    public static function granted(SingleFlightTicket $ticket, ExecutionGrant $grant): self
    {
        return new self($ticket, $grant);
    }

    public static function replay(SingleFlightTicket $ticket): self
    {
        return new self($ticket, null);
    }

    public function idempotentHit(): bool
    {
        return $this->executionGrant === null;
    }

    /**
     * 只有新 winner 能取执行授权；幂等重放调用此方法是编程错误。
     *
     * @throws LockUnavailable
     */
    public function requireGrant(): ExecutionGrant
    {
        if (!$this->executionGrant instanceof ExecutionGrant) {
            throw new LockUnavailable('idempotent_replay', '幂等重放只返回原申请单，不返回新的执行租约');
        }

        return $this->executionGrant;
    }
}
