<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

return [
    // 兼容旧 base_version 客户端；高级运维可用 DB_REQUIRE_DEPT_VERSION=true 提前收口。
    'require_dept_version' => filter_var(env('DB_REQUIRE_DEPT_VERSION', false), FILTER_VALIDATE_BOOLEAN),
];
