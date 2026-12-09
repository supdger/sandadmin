<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Auth;

/**
 * 跨体系护栏：只负责识别并拒绝 SandIAM 令牌进入平台后台链路。
 * SandIAM 自身验签在 AccessTokenIssuer 完成，这里不做信任判断。
 */
final class IamTokenBoundary
{
    public static function isSandIamCredential(string $token): bool
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return false;
        }
        $payload = base64_decode(strtr($parts[1], '-_', '+/'), true);
        if ($payload === false) {
            return false;
        }
        $decoded = json_decode($payload, true);
        if (!is_array($decoded)) {
            return false;
        }

        return ($decoded['typ'] ?? null) === 'iam_access'
            || ($decoded['typ'] ?? null) === 'iam_id'
            || ($decoded['aud'] ?? null) === 'sandiam';
    }
}
