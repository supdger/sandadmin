<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

/** 同一逻辑连接的用途隔离：未登记用途必须明确失败，禁止静默落到一致性语义不同的连接。 */
enum ConnectionUsage: string
{
    case RuntimeWrite = 'runtime_write';
    case RuntimeRead = 'runtime_read';
    case Migration = 'migration';
}
