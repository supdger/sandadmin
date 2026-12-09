<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

/** 命名连接归属：宿主连接与插件连接分权登记，插件不得借注册表越权访问。 */
enum ConnectionOwnerType: string
{
    case Host = 'host';
    case Plugin = 'plugin';
}
