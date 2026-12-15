<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Exception\DomainException;

/** 高危操作缺少仍有效的 sudo 窗口。 */
final class SudoRequiredException extends DomainException
{
    public function __construct()
    {
        parent::__construct('需要再次验证后才能继续', ErrorCodeRegistry::SUDO_REQUIRED, [], 403);
    }
}
