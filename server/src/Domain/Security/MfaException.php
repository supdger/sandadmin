<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Exception\DomainException;

/** 双因素业务拒绝；消息永不带密钥、验证码或恢复码内容。 */
final class MfaException extends DomainException
{
    /** @param array<string, string> $fields */
    private function __construct(string $message, string $code, array $fields, int $status)
    {
        parent::__construct($message, $code, $fields, $status);
    }

    public static function invalidCode(): self
    {
        return new self('验证码不正确或已经过期', ErrorCodeRegistry::MFA_CODE_INVALID, ['code' => '验证码不正确或已经过期'], 422);
    }

    public static function alreadyEnabled(): self
    {
        return new self('双因素已经开启，请先重置后再绑定', ErrorCodeRegistry::MFA_ALREADY_ENABLED, [], 409);
    }

    public static function notEnabled(): self
    {
        return new self('双因素还没有开启', ErrorCodeRegistry::MFA_NOT_ENABLED, [], 409);
    }

    public static function required(): self
    {
        return new self('当前账号按安全策略必须开启双因素', ErrorCodeRegistry::MFA_REQUIRED, [], 403);
    }

    public static function enrollmentRequired(): self
    {
        return new self('请先完成双因素绑定', ErrorCodeRegistry::MFA_ENROLLMENT_REQUIRED, [], 403);
    }

    public static function targetNotFound(): self
    {
        return new self('用户不存在', ErrorCodeRegistry::USER_NOT_FOUND, [], 404);
    }
}
