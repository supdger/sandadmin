<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

/** 规范化 PDO 驱动：逻辑连接名不随 PostgreSQL/MySQL 部署方言改变。 */
enum ConnectionDriver: string
{
    case PdoMysql = 'pdo_mysql';
    case PdoPgsql = 'pdo_pgsql';
}
