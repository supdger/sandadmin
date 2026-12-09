<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/** 审计事件异步队列：append 返回即代表事件已被队列安全受理，flush 只移除已持久投递部分。 */
interface AuditEventQueueInterface
{
    public function append(AuditEvent $event): void;

    /** @return int 本轮成功持久投递的事件数；失败时抛出且未成功部分保留 */
    public function flush(): int;

    public function pendingCount(): int;

    public function pendingBytes(): int;

    public function batchSize(): int;
}
