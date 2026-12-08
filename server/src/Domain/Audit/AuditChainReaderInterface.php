<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/** 审计链读取端口；校验器依赖本端口，不关心底层是库表、列式库还是 WORM 导出。 */
interface AuditChainReaderInterface
{
    /** @return list<AuditChainRecord> 从创世记录开始、按 chain_seq 升序的完整链 */
    public function chainRecords(string $chainKey): array;

    public function chainHead(string $chainKey): AuditChainHead;
}
