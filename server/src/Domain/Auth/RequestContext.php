<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Auth;

/**
 * 单个请求的身份与元数据。只随该请求的对象传递，禁止放进进程级可变状态。
 * credentialId 是已核实凭证的稳定标识（不是令牌原文），orgId 是本次请求的
 * 活动组织；匿名请求两者都为空。权限版本只从用户快照读取，匿名请求恒为 0。
 */
final readonly class RequestContext
{
    public function __construct(
        public ?AuthenticatedUser $user,
        public string $requestId,
        public ?int $orgId = null,
        public ?string $credentialId = null,
    ) {
        if ($this->requestId === '') {
            throw new \InvalidArgumentException('request_id 不能为空');
        }
        if ($this->orgId !== null && $this->orgId < 1) {
            throw new \InvalidArgumentException('组织号必须 ≥ 1');
        }
        if ($this->credentialId === '') {
            throw new \InvalidArgumentException('凭证标识不能为空');
        }
    }

    public function authzVersion(): int
    {
        $user = $this->user;

        return $user === null ? 0 : $user->authzVersion;
    }
}
