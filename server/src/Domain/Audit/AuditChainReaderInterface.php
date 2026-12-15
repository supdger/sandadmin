<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/** 审计链读取端口；校验器依赖本端口，不关心底层是库表、列式库还是 WORM 导出。 */
interface AuditChainReaderInterface
{
    /**
     * 按游标读取升序链记录。afterSequence 是排他下界，throughSequence 是
     * 高水位包含上界；实现必须带 limit 返回，调用方循环推进，禁止整链一次性进内存。
     *
     * @return list<AuditChainRecord>
     */
    public function chainRecords(string $chainKey, int $afterSequence = 0, ?int $throughSequence = null, int $limit = 500): array;

    /** 当前链头高水位；校验时先读它，之后只验证不超过该序号的一致性快照。 */
    public function chainHead(string $chainKey): AuditChainHead;

    /** 同一读取快照内是否存在高于指定序号的链事件；该检查不得被展示副本列过滤。 */
    public function hasChainEventAfter(string $chainKey, int $sequence): bool;
}
