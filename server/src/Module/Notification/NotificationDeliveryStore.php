<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Notification;

/** 渲染结果落地端口；批量写入由实现方同事务完成。 */
interface NotificationDeliveryStore
{
    /**
     * @param list<int> $userIds
     * @return int 实际写入条数
     */
    public function insertMany(array $userIds, string $sourceCode, string $text, ?string $link): int;
}
