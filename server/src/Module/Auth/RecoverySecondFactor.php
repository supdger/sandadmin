<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

/**
 * 找回密码与双因素认证的扩展点。未来接入 TOTP 时在此校验 proof；
 * 校验失败必须抛业务异常且不得核销重置令牌。
 */
interface RecoverySecondFactor
{
    /** @param array<string, mixed> $proof 请求体里的 second_factor 对象 */
    public function assertEligible(int $userId, array $proof): void;
}
