<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

/**
 * L0 幂等 + L1 全局单飞门禁接口。
 * 生产映射到 sand_system_lifecycle_request 与 uk_sand_system_lifecycle_request_single_flight，
 * 复用既有唯一索引，不新增重复 active_key 列。
 */
interface SingleFlightGateInterface
{
    /**
     * 登记并占领唯一活动申请槽（不排队）；同键同摘要幂等命中，
     * 同键异摘要抛 idempotency_conflict，已有活动申请抛 single_flight_busy。
     *
     * @throws LockUnavailable
     */
    public function claim(
        string $requestId,
        string $requestHash,
        string $source,
        string $actorRef,
    ): SingleFlightTicket;

    /**
     * 核验当前 fencing token 后提交终态并释放单飞槽位。
     * 若 fence 落后于已记录代次，必须拒绝提交（防止旧执行器覆盖成功状态）。
     *
     * @throws LockUnavailable
     */
    public function settle(SingleFlightTicket $ticket, int $fenceToken, string $targetState): void;

    /**
     * 记录当前活动申请认领的最新 fencing token（接管或首次拿租约时推进）。
     *
     * @throws LockUnavailable
     */
    public function bindFence(SingleFlightTicket $ticket, int $fenceToken): void;

    /** 当前活动中的单飞凭证；无活动申请返回 null。 */
    public function activeTicket(): ?SingleFlightTicket;
}
