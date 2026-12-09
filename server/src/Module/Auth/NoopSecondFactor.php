<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

use Sandadmin\Application\Error\ErrorText;

/** 平台后台 TOTP 模块合入前的空扩展实现：不额外放行，也不读取口令或令牌。 */
final class NoopSecondFactor implements RecoverySecondFactor
{
    public function assertEligible(int $userId, array $proof): void
    {
        if ($proof !== []) {
            throw AuthException::invalid(['second_factor' => [ErrorText::detail('second_factor_unsupported')]]);
        }
    }
}
