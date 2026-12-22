<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

return [
    // 装配代次机制默认关闭。只有构建链路已生成完整、签名且通过完整性校验的
    // 不可变代次后，部署方才允许把 enabled 改为 true；开启后任何清单缺失、
    // 摘要不符、签名失败或路径越界都会拒绝启动，绝不回落旧路由清单。
    'enabled' => false,
    // 生产构建固定使用 server/config/plugin/sandadmin/assembly/ 只读随包根。
    'root' => null,
    'active_release' => null,
    'active_path' => null,
];
