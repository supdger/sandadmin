<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** 工具执行时的组织与操作人上下文；只由调用链传入，不从请求参数或全局状态读取。 */
final readonly class AiToolContext
{
    public function __construct(
        public int $orgId,
        public int $actorId,
        public string $requestId,
    ) {
        if ($orgId < 1 || $actorId < 1) {
            throw new \InvalidArgumentException('工具上下文组织号与操作人号必须是正整数');
        }
        if ($requestId === '' || strpbrk($requestId, "\r\n") !== false) {
            throw new \InvalidArgumentException('工具上下文 request_id 非法');
        }
    }
}
