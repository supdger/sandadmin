<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

final readonly class AiMessage
{
    public function __construct(
        public AiRole $role,
        public string $content,
    ) {
        if ($content === '') {
            throw new \InvalidArgumentException('AI 消息内容不能为空');
        }
        if (!mb_check_encoding($content, 'UTF-8')) {
            throw new \InvalidArgumentException('AI 消息内容必须是合法 UTF-8');
        }
    }

    public function withContent(string $content): self
    {
        return new self($this->role, $content);
    }
}
