<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Dict;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;

/** 选项管理业务异常。错误码只用已登记的码。 */
final class DictException extends \RuntimeException
{
    /**
     * @param array<string, list<string>> $fields
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $fields = [],
    ) {
        parent::__construct($message);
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

    public static function typeNotFound(): self
    {
        return new self(404, ErrorCodeRegistry::NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::NOT_FOUND), []);
    }

    public static function itemNotFound(): self
    {
        return new self(404, ErrorCodeRegistry::NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::NOT_FOUND), []);
    }

    public static function typeTaken(string $field = 'name'): self
    {
        return new self(409, ErrorCodeRegistry::DICT_TYPE_TAKEN, ErrorText::forCode(ErrorCodeRegistry::DICT_TYPE_TAKEN), [$field => [ErrorText::forCode(ErrorCodeRegistry::DICT_TYPE_TAKEN)]]);
    }

    public static function itemTaken(string $field = 'label'): self
    {
        return new self(409, ErrorCodeRegistry::DICT_ITEM_TAKEN, ErrorText::forCode(ErrorCodeRegistry::DICT_ITEM_TAKEN), [$field => [ErrorText::forCode(ErrorCodeRegistry::DICT_ITEM_TAKEN)]]);
    }
}
