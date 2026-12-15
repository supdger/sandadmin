<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/** 审计链被篡改、截断或链头不一致时抛出；消息只描述结构性事实，不带 payload。 */
final class AuditChainViolationException extends \RuntimeException
{
}
