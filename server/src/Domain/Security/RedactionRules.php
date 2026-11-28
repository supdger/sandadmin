<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/** 统一脱敏规则表；CLI、PHP error_log 与 Monolog 处理器只能取这一份。 */
final class RedactionRules
{
    private function __construct()
    {
    }

    /** @return list<RedactionRule> */
    public static function all(): array
    {
        return [
            new RedactionRule(SensitiveKind::Password, ['password', 'passphrase'], null),
            new RedactionRule(SensitiveKind::Token, ['token', 'authorization', 'cookie'], null),
            new RedactionRule(SensitiveKind::Secret, ['secret', 'api_key', 'credential', 'private_key'], null),
            new RedactionRule(SensitiveKind::Phone, ['phone', 'mobile'], '~(?<!\d)1[3-9]\d{9}(?!\d)~'),
            new RedactionRule(
                SensitiveKind::IdCard,
                ['id_card', 'identity_card', 'id_number', 'certificate_number', 'passport', 'license_number'],
                '~(?<![0-9A-Za-z])\d{6}(?:18|19|20)\d{2}(?:0[1-9]|1[0-2])(?:0[1-9]|[12]\d|3[01])\d{3}[0-9Xx](?![0-9A-Za-z])~',
            ),
        ];
    }
}
