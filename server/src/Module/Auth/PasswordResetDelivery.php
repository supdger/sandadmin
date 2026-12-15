<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

/** 找回密码投递通道。实现类不得把令牌、验证码或口令写进日志。 */
interface PasswordResetDelivery
{
    public function channel(): string;

    public function available(): bool;

    /** 发送重置凭据；明文只出现在邮件或短信正文，不落库、不落日志。 */
    public function sendResetProof(string $target, string $proof): void;
}
