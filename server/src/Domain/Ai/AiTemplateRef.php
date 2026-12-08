<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** 一次调用对模板版本的显式引用；version 为 null 时取注册表中的最高版本。 */
final readonly class AiTemplateRef
{
    public function __construct(
        public string $name,
        public ?int $version = null,
    ) {
        if (!preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $name)) {
            throw new \InvalidArgumentException('提示词模板引用名格式非法');
        }
        if ($version !== null && $version < 1) {
            throw new \InvalidArgumentException('提示词模板引用版本必须是正整数');
        }
    }
}
