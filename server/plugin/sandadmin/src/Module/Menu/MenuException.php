<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Menu;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;

/** 菜单管理业务异常。错误码只用契约里已登记的码。失败不得伪装成 200。 */
final class MenuException extends \RuntimeException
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

    public static function notFound(): self
    {
        return new self(404, ErrorCodeRegistry::MENU_NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::MENU_NOT_FOUND), []);
    }

    public static function locked(string $message): self
    {
        return new self(409, ErrorCodeRegistry::MENU_LOCKED, $message, []);
    }

    public static function badUrl(): self
    {
        return new self(422, ErrorCodeRegistry::MENU_URL_INVALID, ErrorText::forCode(ErrorCodeRegistry::MENU_URL_INVALID), ['url' => [ErrorText::forCode(ErrorCodeRegistry::MENU_URL_INVALID)]]);
    }

    public static function tooDeep(): self
    {
        return new self(422, ErrorCodeRegistry::MENU_DEPTH_EXCEEDED, ErrorText::forCode(ErrorCodeRegistry::MENU_DEPTH_EXCEEDED), ['parent_key' => [ErrorText::forCode(ErrorCodeRegistry::MENU_DEPTH_EXCEEDED)]]);
    }

    public static function stale(): self
    {
        return new self(409, ErrorCodeRegistry::STALE_VERSION, ErrorText::forCode(ErrorCodeRegistry::STALE_VERSION), []);
    }
}
