<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Config;

use Sandadmin\Application\Error\ErrorText;

final class ConfigException extends \RuntimeException
{
    private function __construct(
        string $message,
        public readonly bool $isMissingValue = false,
    ) {
        parent::__construct($message);
    }

    public static function invalidType(string $type): self
    {
        return new self(ErrorText::detail('config_type_unsupported_prefix') . $type);
    }

    public static function unknownKey(string $key): self
    {
        return new self(ErrorText::detail('config_key_unregistered_prefix') . $key);
    }

    public static function invalidKey(string $key): self
    {
        return new self(ErrorText::detail('config_key_format_invalid_prefix') . $key);
    }

    public static function invalidValue(string $key, string $reason): self
    {
        return new self(ErrorText::detail('config_prefix') . $key . ErrorText::detail('invalid_suffix') . $reason);
    }

    public static function missingValue(string $key): self
    {
        return new self(ErrorText::detail('config_prefix') . $key . ErrorText::detail('required_value_missing_suffix'), true);
    }

    public static function overrideDenied(string $key): self
    {
        return new self(ErrorText::detail('config_prefix') . $key . ErrorText::detail('org_override_forbidden_suffix'));
    }

    public static function scopeInvalid(string $scope): self
    {
        return new self(ErrorText::detail('config_org_key_format_invalid_prefix') . $scope);
    }
}
