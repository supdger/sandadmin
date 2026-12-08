<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Config;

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
        return new self('不支持的配置类型：' . $type);
    }

    public static function unknownKey(string $key): self
    {
        return new self('未登记的配置键：' . $key);
    }

    public static function invalidKey(string $key): self
    {
        return new self('配置键格式非法：' . $key);
    }

    public static function invalidValue(string $key, string $reason): self
    {
        return new self('配置 ' . $key . ' 不合法：' . $reason);
    }

    public static function missingValue(string $key): self
    {
        return new self('配置 ' . $key . ' 缺少必填值', true);
    }

    public static function overrideDenied(string $key): self
    {
        return new self('配置 ' . $key . ' 不允许组织覆盖');
    }

    public static function scopeInvalid(string $scope): self
    {
        return new self('配置组织标识格式非法：' . $scope);
    }
}
