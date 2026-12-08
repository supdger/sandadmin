<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Exception\DomainException;

/** sudo 验证在账号维度超限；不透露口令或第二因子失败细节。 */
final class SudoThrottledException extends DomainException
{
    public function __construct(public readonly int $retryAfterSeconds)
    {
        parent::__construct('请求太频繁，请稍后再试', ErrorCodeRegistry::RATE_LIMITED, [], 429);
    }
}
