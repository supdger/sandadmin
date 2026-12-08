<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Notification;

/** 定向投递目标：可按组织、角色、指定用户组合，最终收件人取并集去重。 */
final readonly class NotificationTarget
{
    /**
     * @param list<string> $roleCodes
     * @param list<int> $userIds
     */
    public function __construct(
        public ?int $orgId = null,
        public array $roleCodes = [],
        public array $userIds = [],
    ) {
        if ($this->orgId !== null && $this->orgId < 1) {
            throw NotificationException::invalid(['org_id' => ['组织编号不正确']]);
        }
        if ($this->orgId === null && $this->roleCodes === [] && $this->userIds === []) {
            throw NotificationException::invalid(['target' => ['投递目标不能为空']]);
        }
        foreach ($this->roleCodes as $code) {
            if (preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $code) !== 1) {
                throw NotificationException::invalid(['role_codes' => ['角色编码不正确']]);
            }
        }
        foreach ($this->userIds as $userId) {
            if ($userId < 1) {
                throw NotificationException::invalid(['user_ids' => ['用户编号不正确']]);
            }
        }
    }

    public static function users(int ...$userIds): self
    {
        return new self(null, [], array_values($userIds));
    }

    public static function roles(string ...$roleCodes): self
    {
        return new self(null, array_values($roleCodes), []);
    }

    public static function organization(int $orgId): self
    {
        return new self($orgId, [], []);
    }
}
