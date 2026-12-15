<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Audit;

/** 审计库表写入或读取失败；安全审计故障按 fail-closed 处理，不降级丢事件。 */
final class AuditStorageException extends \RuntimeException
{
}
