<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Exception\DomainException;

/** sudo 口令或第二因子校验失败；不区分失败原因，避免泄露账号状态。 */
final class SudoVerificationException extends DomainException
{
    public function __construct()
    {
        parent::__construct('再验证没有通过，请重新输入', ErrorCodeRegistry::SUDO_VERIFICATION_FAILED, [], 403);
    }
}
