<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Config;

final class ConfigScope
{
    private const PLATFORM_OWNER = 'platform';

    private function __construct(
        public readonly string $layer,
        public readonly string $ownerKey,
    ) {
    }

    public static function platform(): self
    {
        return new self('platform', self::PLATFORM_OWNER);
    }

    public static function org(string $orgKey): self
    {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,62}\z/', $orgKey) !== 1) {
            throw ConfigException::scopeInvalid($orgKey);
        }

        return new self('org', $orgKey);
    }

    public function isPlatform(): bool
    {
        return $this->layer === 'platform';
    }
}
