<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Security;

/**
 * 限流计数用的 IP 规范化：IPv4 按单地址；IPv4-mapped IPv6 先归一；
 * 其余 IPv6 按 /64 聚合，非法地址进固定 unknown 桶。
 */
final class ClientIpBucket
{
    public static function normalize(string $ip): string
    {
        $packed = @inet_pton(trim($ip));
        if ($packed === false) {
            return 'unknown';
        }
        if (strlen($packed) === 4) {
            $normalized = inet_ntop($packed);

            return is_string($normalized) ? $normalized : 'unknown';
        }
        if (strlen($packed) !== 16) {
            return 'unknown';
        }

        $mappedPrefix = str_repeat("\0", 10) . "\xff\xff";
        if (substr($packed, 0, 12) === $mappedPrefix) {
            $ipv4 = inet_ntop(substr($packed, 12));

            return is_string($ipv4) ? $ipv4 : 'unknown';
        }

        $network = substr($packed, 0, 8) . str_repeat("\0", 8);
        $normalized = inet_ntop($network);

        return is_string($normalized) ? $normalized . '/64' : 'unknown';
    }
}
