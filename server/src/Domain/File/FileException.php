<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\File;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;

/** 契约错误：status/code/message/fields 与 api-conventions §2.2/§2.4 一致。 */
final class FileException extends \RuntimeException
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
        parent::__construct($message, 0, $previous);
    }

    /** @param array<string, list<string>> $fields */
    public static function invalid(array $fields, ?string $message = null): self
    {
        return new self(400, ErrorCodeRegistry::VALIDATION_FAILED, $message ?? ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), $fields);
    }

    public static function notFound(): self
    {
        return new self(404, ErrorCodeRegistry::FILE_NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::FILE_NOT_FOUND), []);
    }

    public static function tooLarge(): self
    {
        return new self(413, ErrorCodeRegistry::FILE_TOO_LARGE, ErrorText::forCode(ErrorCodeRegistry::FILE_TOO_LARGE), []);
    }

    public static function typeNotAllowed(): self
    {
        return new self(422, ErrorCodeRegistry::FILE_TYPE_NOT_ALLOWED, ErrorText::forCode(ErrorCodeRegistry::FILE_TYPE_NOT_ALLOWED), []);
    }

    public static function denied(): self
    {
        return new self(403, ErrorCodeRegistry::PERMISSION_DENIED, ErrorText::forCode(ErrorCodeRegistry::PERMISSION_DENIED), []);
    }

    public static function unauthenticated(): self
    {
        return new self(401, ErrorCodeRegistry::UNAUTHENTICATED, ErrorText::forCode(ErrorCodeRegistry::UNAUTHENTICATED), []);
    }

    public static function internal(string $message, ?\Throwable $previous = null): self
    {
        return new self(500, ErrorCodeRegistry::INTERNAL_ERROR, $message, [], $previous);
    }

    public static function idempotencyReused(): self
    {
        return new self(409, ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED, ErrorText::forCode(ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED), []);
    }

    /** 契约组装层出口前的兜底：错误码必须保持 §2.4 大写蛇形枚举。 */
    public static function assertCode(string $code): void
    {
        if (preg_match(self::CODE_PATTERN, $code) !== 1) {
            throw new \InvalidArgumentException('error code 必须是大写蛇形枚举');
        }
    }
}
