<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Config;

enum ConfigType: string
{
    case Boolean = 'bool';
    case Integer = 'int';
    case Float = 'float';
    case Text = 'string';
    case Json = 'json';
    case Secret = 'secret';

    public static function fromName(string $name): self
    {
        return self::tryFrom($name) ?? throw ConfigException::invalidType($name);
    }
}
