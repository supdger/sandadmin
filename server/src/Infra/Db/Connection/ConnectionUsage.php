<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

/**
 * 同一逻辑连接的用途隔离：主写、只读副本与迁移会话分别缓存、分别清理。
 * 没有登记的用途必须明确报错，禁止静默落到一致性语义不同的连接。
 */
enum ConnectionUsage: string
{
    case RuntimeWrite = 'runtime_write';
    case RuntimeRead = 'runtime_read';
    case Migration = 'migration';
}
