<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\File;

use Sandadmin\Application\Error\ErrorText;

/** 一次请求里「谁在操作文件」的身份；权限码清单只由可信登录/角色解析给出。 */
final readonly class FileActor
{
    /** @param list<string> $permissions 持有的权限码；'*' 表示全部（超管） */
    public function __construct(
        public int $userId,
        public array $permissions,
        public ?int $orgId = null,
    ) {
        if ($userId < 1) {
            throw new \InvalidArgumentException('user_id 必须为正整数');
        }
        if ($orgId !== null && $orgId < 1) {
            throw new \InvalidArgumentException(ErrorText::detail('org_id_positive_integer_required'));
        }
    }

    /** 文件写入/分片会话必须绑定可信请求组织；缺少组织时 fail-closed。 */
    public function requireOrgId(): int
    {
        return $this->orgId ?? throw FileException::denied();
    }

    public function can(string $permission): bool
    {
        return in_array($permission, $this->permissions, true)
            || in_array('*', $this->permissions, true);
    }
}
