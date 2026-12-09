<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/** 支持一致快照读取的审计链端口；链头与分页记录必须在同一快照内。 */
interface AuditConsistentReaderInterface
{
    /** @param \Closure(): mixed $read */
    public function consistentRead(\Closure $read): mixed;
}
