<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\SandIam;

/** RS256 JWT 编解码；只支持 SandIAM 需要的窄口径，不接第三方令牌。 */
final class Rs256Jwt
{
    private function __construct()
    {
    }

    /** @param array<string, mixed> $claims */
    public static function encode(array $claims, string $privatePem, string $kid): string
    {
        $header = self::json(['alg' => 'RS256', 'kid' => $kid, 'typ' => 'JWT']);
        $payload = self::json($claims);
        $input = self::b64($header) . '.' . self::b64($payload);
        $signature = '';
        if (!openssl_sign($input, $signature, $privatePem, OPENSSL_ALGO_SHA256) || !is_string($signature)) {
            throw new \RuntimeException('SandIAM 令牌签名失败');
        }

        return $input . '.' . self::b64($signature);
    }

    /**
     * @return array<string, mixed>
     */
    public static function decodeVerified(string $token, string $publicPem, string $kid): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw SandIamException::unauthorized('令牌格式不正确');
        }
        $header = self::jsonDecode(self::unb64($parts[0]));
        $payload = self::jsonDecode(self::unb64($parts[1]));
        $signature = self::unb64($parts[2]);
        if (($header['alg'] ?? null) !== 'RS256' || ($header['kid'] ?? null) !== $kid) {
            throw SandIamException::unauthorized('令牌不是 SandIAM 签发的有效凭证');
        }
        $input = $parts[0] . '.' . $parts[1];
        if (openssl_verify($input, $signature, $publicPem, OPENSSL_ALGO_SHA256) !== 1) {
            throw SandIamException::unauthorized('令牌签名不正确');
        }

        return $payload;
    }

    public static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function unb64(string $encoded): string
    {
        $padded = strtr($encoded, '-_', '+/');
        $padded .= str_repeat('=', (4 - strlen($padded) % 4) % 4);
        $raw = base64_decode($padded, true);
        if ($raw === false) {
            throw SandIamException::unauthorized('令牌编码不正确');
        }

        return $raw;
    }

    /** @param array<string, mixed> $value */
    private static function json(array $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('JWT JSON 编码失败');
        }

        return $json;
    }

    /** @return array<string, mixed> */
    private static function jsonDecode(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            throw SandIamException::unauthorized('令牌内容不正确');
        }
        $payload = [];
        foreach ($decoded as $key => $value) {
            if (!is_string($key)) {
                throw SandIamException::unauthorized('令牌内容不正确');
            }
            $payload[$key] = $value;
        }

        return $payload;
    }
}
