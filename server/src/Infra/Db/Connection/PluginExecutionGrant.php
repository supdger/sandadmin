<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

/**
 * 单次插件执行的能力令牌。令牌本身不携带插件名或注册表；
 * 只有当前 PluginExecutionScope 登记的同一个对象实例能换取连接身份。
 */
final class PluginExecutionGrant
{
}
