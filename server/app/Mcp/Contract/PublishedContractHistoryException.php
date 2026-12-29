<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\Mcp\Contract;

use RuntimeException;

/** 可信发布历史不可用、被篡改或完整性校验失败时抛出。 */
final class PublishedContractHistoryException extends RuntimeException
{
}
