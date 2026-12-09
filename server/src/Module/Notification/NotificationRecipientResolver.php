<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Notification;

/** 把组织/角色/用户定向条件解析成真实收件人；解析必须读共享数据面。 */
interface NotificationRecipientResolver
{
    /** @return list<int> 去重后的启用用户编号 */
    public function resolve(NotificationTarget $target): array;
}
