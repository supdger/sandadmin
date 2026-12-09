<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

/** 命名连接未登记、重复登记或越权访问时的明确失败。 */
final class ConnectionAccessException extends \RuntimeException
{
}
