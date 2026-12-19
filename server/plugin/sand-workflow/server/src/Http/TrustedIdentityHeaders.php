<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Http;

final class TrustedIdentityHeaders
{
    /**
     * 请求头名大小写不敏感；先删净客户端自报值，再追加宿主解析出的唯一身份。
     *
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    public static function overwrite(array $headers, int $orgId, int $actorId): array
    {
        foreach (array_keys($headers) as $name) {
            if (strcasecmp($name, 'X-Org-Id') === 0 || strcasecmp($name, 'X-Actor-Id') === 0) {
                unset($headers[$name]);
            }
        }
        $headers['X-Org-Id'] = (string) $orgId;
        $headers['X-Actor-Id'] = (string) $actorId;

        return $headers;
    }
}
