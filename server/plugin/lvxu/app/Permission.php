<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\app;

/** 插件权限声明注解；契约构建按文本对齐权限码。 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_CLASS)]
final class Permission
{
    public function __construct(
        public ?string $title = null,
        public ?string $code = null,
    ) {
    }
}
