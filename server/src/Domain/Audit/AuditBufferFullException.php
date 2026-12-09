<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/** 审计缓冲达到背压上限；宁可拒绝未审计操作，也不静默丢安全事件。 */
final class AuditBufferFullException extends \RuntimeException
{
}
