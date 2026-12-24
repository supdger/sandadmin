<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

/**
 * 连接预算核验的确定性失败：预算产物缺失、max_connections 不可读或需求超红线。
 * 重拉 worker 永远改变不了结果，启动守卫据此走主进程拒启而不是进程级崩溃。
 */
final class ConnectionBudgetException extends \RuntimeException
{
}
