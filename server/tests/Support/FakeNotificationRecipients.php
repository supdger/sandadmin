<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Module\Notification\NotificationRecipientResolver;
use Sandadmin\Module\Notification\NotificationTarget;

/** 内存定向解析：显式用户 + role:<code> 形式角色，organization 返回组织白名单。 */
final class FakeNotificationRecipients implements NotificationRecipientResolver
{
    /**
     * @param array<string, list<int>> $roleUsers
     * @param array<int, list<int>> $orgUsers
     */
    public function __construct(
        private readonly array $roleUsers = [],
        private readonly array $orgUsers = [],
    ) {
    }

    /** @var list<NotificationTarget> */
    public array $targets = [];

    public function resolve(NotificationTarget $target): array
    {
        $this->targets[] = $target;
        $ids = [];
        foreach ($target->userIds as $userId) {
            $ids[$userId] = true;
        }
        foreach ($target->roleCodes as $roleCode) {
            foreach ($this->roleUsers[$roleCode] ?? [] as $userId) {
                $ids[$userId] = true;
            }
        }
        if ($target->orgId !== null) {
            foreach ($this->orgUsers[$target->orgId] ?? [] as $userId) {
                $ids[$userId] = true;
            }
        }
        $result = array_map('intval', array_keys($ids));
        sort($result);

        return $result;
    }
}
