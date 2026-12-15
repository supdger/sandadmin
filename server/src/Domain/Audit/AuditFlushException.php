<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/** 批次刷盘失败；事件仍保留在缓冲里，调用方不得清空重试队列。 */
final class AuditFlushException extends \RuntimeException
{
}
