<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/**
 * 键名脱敏段：密码、令牌、TOTP 密钥、私钥、Cookie、会话、验证码等键
 * 在任意嵌套深度命中即替换。宁严勿宽：审计只保留排障所需事实，不留凭据材料。
 */
final class SensitiveKeyRedactor implements AuditRedactionStage
{
    public const PLACEHOLDER = '[已脱敏]';

    /** @var list<string> */
    private const EXACT_COMPACT_KEYS = [
        'password',
        'passwd',
        'pwd',
        'secret',
        'token',
        'apikey',
        'appsecret',
        'privatekey',
        'accesskey',
        'credential',
        'credentials',
        'authorization',
        'cookie',
        'session',
        'sessionid',
        'sessiontoken',
        'accesstoken',
        'refreshtoken',
        'idtoken',
        'csrftoken',
        'xsrftoken',
        'clientsecret',
        'passwordhash',
        'loginticket',
        'smscode',
        'captchaanswer',
        'recoverycode',
        'recoverycodes',
        'totp',
        'totpsecret',
        'otpsecret',
        'sandsession',
    ];

    /** @var list<string> */
    private const SECRET_WORDS = [
        'password',
        'passwd',
        'pwd',
        'secret',
        'token',
        'key',
        'credential',
        'credentials',
        'authorization',
        'cookie',
        'session',
        'totp',
        'otp',
        'captcha',
    ];

    public function redactArray(array $payload): array
    {
        $redacted = [];
        foreach ($payload as $key => $value) {
            $redacted[$key] = self::isSecretKey((string) $key) ? self::redactSecretValue($value) : $this->redactNested($value);
        }

        return $redacted;
    }

    public function redactText(string $text): string
    {
        return $text;
    }

    private function redactNested(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        return $this->redactArray($value);
    }

    private static function redactSecretValue(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        if (is_array($value) && (array_key_exists('before', $value) || array_key_exists('after', $value))) {
            // 敏感字段差异是封闭形状：除 before/after 外的任何附带键都可能
            // 成为绕过脱敏的侧袋，一律丢弃而不是递归保留。
            $diff = [];
            if (array_key_exists('before', $value)) {
                $diff['before'] = $value['before'] === null ? null : self::PLACEHOLDER;
            }
            if (array_key_exists('after', $value)) {
                $diff['after'] = $value['after'] === null ? null : self::PLACEHOLDER;
            }

            return $diff;
        }

        return self::PLACEHOLDER;
    }

    private static function isSecretKey(string $key): bool
    {
        $lower = strtolower($key);
        $compact = preg_replace('/[^a-z0-9]/', '', $lower);
        if (is_string($compact) && $compact !== '' && in_array($compact, self::EXACT_COMPACT_KEYS, true)) {
            return true;
        }
        $snaked = preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $key);
        $words = preg_split('/[^a-zA-Z0-9]+/', strtolower(is_string($snaked) ? $snaked : $key), -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false) {
            return false;
        }
        foreach ($words as $word) {
            if (in_array($word, self::SECRET_WORDS, true)) {
                return true;
            }
        }

        return false;
    }
}
