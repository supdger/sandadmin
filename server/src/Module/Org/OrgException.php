<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Org;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;

/**
 * 组织模块（用户、部门、角色、岗位）业务异常。
 * 错误码只用 api-conventions 已登记的码。
 */
final class OrgException extends \RuntimeException
{
    private const CODE_PATTERN = '/^[A-Z][A-Z0-9_]*$/';

    /**
     * @param array<string, list<string>> $fields
     */
    private function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $fields,
        ?\Throwable $previous = null,
    ) {
        if (preg_match(self::CODE_PATTERN, $errorCode) !== 1) {
            throw new \InvalidArgumentException('error code 必须是大写蛇形枚举');
        }
        parent::__construct($message, 0, $previous);
    }

    /** @param array<string, list<string>> $fields */
    public static function invalid(array $fields, ?string $message = null): self
    {
        return new self(422, ErrorCodeRegistry::VALIDATION_FAILED, $message ?? ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), $fields);
    }

    public static function unauthenticated(): self
    {
        return new self(401, ErrorCodeRegistry::UNAUTHENTICATED, ErrorText::forCode(ErrorCodeRegistry::UNAUTHENTICATED), []);
    }

    public static function denied(): self
    {
        return new self(403, ErrorCodeRegistry::PERMISSION_DENIED, ErrorText::forCode(ErrorCodeRegistry::PERMISSION_DENIED), []);
    }

    public static function sudoRequired(): self
    {
        return new self(403, ErrorCodeRegistry::SUDO_REQUIRED, ErrorText::detail('sudo_operation_required'), []);
    }

    public static function userNotFound(): self
    {
        return new self(404, ErrorCodeRegistry::USER_NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::USER_NOT_FOUND), []);
    }

    public static function deptNotFound(): self
    {
        return new self(404, ErrorCodeRegistry::DEPT_NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::DEPT_NOT_FOUND), []);
    }

    public static function postNotFound(): self
    {
        return new self(404, ErrorCodeRegistry::POST_NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::POST_NOT_FOUND), []);
    }

    public static function roleNotFound(): self
    {
        return new self(404, ErrorCodeRegistry::NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::NOT_FOUND), []);
    }

    public static function pluginNotFound(): self
    {
        return new self(404, ErrorCodeRegistry::PLUGIN_NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_NOT_FOUND), []);
    }

    public static function transferBatchNotFound(): self
    {
        return new self(404, ErrorCodeRegistry::TRANSFER_BATCH_NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::TRANSFER_BATCH_NOT_FOUND), []);
    }

    public static function pluginStateInvalid(string $message, \Throwable $previous): self
    {
        return new self(409, ErrorCodeRegistry::PLUGIN_STATE_INVALID, $message, [], $previous);
    }

    public static function usernameTaken(): self
    {
        return new self(409, ErrorCodeRegistry::USERNAME_TAKEN, ErrorText::forCode(ErrorCodeRegistry::USERNAME_TAKEN), ['username' => [ErrorText::forCode(ErrorCodeRegistry::USERNAME_TAKEN)]]);
    }

    public static function phoneTaken(): self
    {
        return new self(422, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::detail('phone_taken'), ['phone' => [ErrorText::detail('phone_taken')]]);
    }

    public static function deptNameTaken(): self
    {
        return new self(409, ErrorCodeRegistry::DEPT_NAME_TAKEN, ErrorText::forCode(ErrorCodeRegistry::DEPT_NAME_TAKEN), ['name' => [ErrorText::forCode(ErrorCodeRegistry::DEPT_NAME_TAKEN)]]);
    }

    public static function deptNotEmpty(string $message): self
    {
        return new self(409, ErrorCodeRegistry::DEPT_NOT_EMPTY, $message, []);
    }

    public static function postNameTaken(): self
    {
        return new self(409, ErrorCodeRegistry::POST_NAME_TAKEN, ErrorText::forCode(ErrorCodeRegistry::POST_NAME_TAKEN), ['name' => [ErrorText::forCode(ErrorCodeRegistry::POST_NAME_TAKEN)]]);
    }

    public static function roleNameTaken(): self
    {
        return new self(409, ErrorCodeRegistry::ROLE_NAME_TAKEN, ErrorText::forCode(ErrorCodeRegistry::ROLE_NAME_TAKEN), ['name' => [ErrorText::forCode(ErrorCodeRegistry::ROLE_NAME_TAKEN)]]);
    }

    public static function systemRole(): self
    {
        return new self(403, ErrorCodeRegistry::SYSTEM_ROLE_READONLY, ErrorText::forCode(ErrorCodeRegistry::SYSTEM_ROLE_READONLY), []);
    }

    public static function lastAdmin(): self
    {
        return new self(409, ErrorCodeRegistry::LAST_ADMIN, ErrorText::forCode(ErrorCodeRegistry::LAST_ADMIN), []);
    }

    public static function disableBlocked(string $message): self
    {
        return new self(409, ErrorCodeRegistry::USER_DISABLE_BLOCKED, $message, []);
    }

    public static function stale(): self
    {
        return new self(409, ErrorCodeRegistry::STALE_VERSION, ErrorText::forCode(ErrorCodeRegistry::STALE_VERSION), []);
    }

    public static function selfLockout(): self
    {
        return new self(403, ErrorCodeRegistry::SELF_LOCKOUT, ErrorText::forCode(ErrorCodeRegistry::SELF_LOCKOUT), []);
    }

    public static function deptRequired(): self
    {
        return new self(422, ErrorCodeRegistry::DEPT_REQUIRED, ErrorText::forCode(ErrorCodeRegistry::DEPT_REQUIRED), ['dept_ids' => [ErrorText::forCode(ErrorCodeRegistry::DEPT_REQUIRED)]]);
    }

    public static function scopeInvalid(): self
    {
        return new self(422, ErrorCodeRegistry::DATA_SCOPE_INVALID, ErrorText::forCode(ErrorCodeRegistry::DATA_SCOPE_INVALID), ['data_scope' => [ErrorText::forCode(ErrorCodeRegistry::DATA_SCOPE_INVALID)]]);
    }

    public static function idempotency(): self
    {
        return new self(409, ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED, ErrorText::forCode(ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED), []);
    }
}
