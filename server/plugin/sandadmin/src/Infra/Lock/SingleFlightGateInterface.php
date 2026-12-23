<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

use Doctrine\DBAL\Connection;

/**
 * L0 幂等 + L1 全局单飞门禁接口。
 * 生产映射到 sand_system_lifecycle_request 与 uk_sand_system_lifecycle_request_single_flight，
 * 复用既有唯一索引，不新增重复 active_key 列。
 */
interface SingleFlightGateInterface
{
    /**
     * 登记并占领唯一活动申请槽（不排队）；同键同摘要幂等命中并返回原申请凭证，
     * 同键异摘要抛 idempotency_conflict，已有活动申请抛 single_flight_busy。
     *
     * details 只承载申请本身的持久元数据；幂等摘要必须覆盖同样的业务字段。
     *
     * @param array{
     *   from_version?: ?string,
     *   to_version?: ?string,
     *   purge_data?: bool,
     *   items?: ?string,
     *   requested_by?: ?int,
     *   executor_id?: ?string,
     *   stage?: ?string
     * } $details
     * @throws LockUnavailable
     */
    public function claim(
        string $requestId,
        string $requestHash,
        string $source,
        string $actorRef,
        string $kind = 'system_upgrade',
        string $targetCode = 'host',
        ?int $packageFileId = null,
        array $details = [],
    ): SingleFlightTicket;

    /**
     * 补偿丢弃一张仍是 queued 且未绑定 executor/fence 的新申请。
     * 只用于租约授予失败后的明确补偿；已绑定、已终态或已被他人接管的申请绝不允许删除。
     * 条件删除未命中时不得误伤，调用方按原失败继续 fail-closed。
     *
     * @throws LockUnavailable
     */
    public function discardUnboundClaim(SingleFlightTicket $ticket): void;

    /**
     * 把申请单、目标与执行 fencing token 原子绑定到持久申请记录。
     * 在租约授予事务内调用时必须传入同一事务连接，失败则整个授予回滚。
     *
     * @throws LockUnavailable
     */
    public function bindFence(
        SingleFlightTicket $ticket,
        int $fenceToken,
        string $executorId,
        ?Connection $transaction = null,
    ): void;

    /**
     * 从主库复核仍存在绑定申请单、目标与 fence 的开放迁移意图。
     * 该核验防止 MySQL DDL 隐式提交后把已失效授权继续当成有效保护。
     *
     * @throws LockUnavailable
     */
    public function assertOpenIntent(
        SingleFlightTicket $ticket,
        int $fenceToken,
        ?Connection $transaction = null,
    ): void;

    /**
     * 核验当前 fencing token 后提交终态并释放单飞槽位。
     * 在租约保护事务内调用时必须传入同一事务连接；fence 不符时不得落终态。
     *
     * @throws LockUnavailable
     */
    public function settle(
        SingleFlightTicket $ticket,
        int $fenceToken,
        string $targetState,
        ?Connection $transaction = null,
    ): void;

    /** 当前活动中的单飞凭证；无活动申请返回 null。 */
    public function activeTicket(): ?SingleFlightTicket;
}
