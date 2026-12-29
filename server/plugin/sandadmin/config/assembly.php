<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

return [
    // 内核默认关闭；部署方在 server/config/plugin/sandadmin/assembly.php 用同样的键覆盖。
    // 两个文件都只按字面量解析，写函数调用或 env() 会拒绝启动。
    // 只有 enabled 决定是否启用；开启后任何校验失败都拒绝启动，不回落旧路由清单。
    'enabled' => false,
    // 生产构建固定使用 server/config/plugin/sandadmin/assembly/ 只读随包根。
    'root' => null,
    'active_release' => null,
    'active_path' => null,
];
