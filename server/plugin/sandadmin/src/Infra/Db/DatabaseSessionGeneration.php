<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

/** 物理会话代次来源；预编译语句只读该值，不反向持有连接配置或凭据。 */
interface DatabaseSessionGeneration
{
    public function generation(): int;
}
