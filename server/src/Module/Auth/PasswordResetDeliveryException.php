<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

/** 邮件投递失败；消息不得包含令牌、口令或 SMTP 密码。 */
final class PasswordResetDeliveryException extends \RuntimeException
{
}
