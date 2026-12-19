<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** AI 工具入参/出参递归脱敏；宁可误伤元数据，也不让凭据进入审计或模型回显。 */
final readonly class AiRedactor
{
    public const PLACEHOLDER = '[已脱敏]';

    private const SECRET_WORDS = [
        'password', 'passwd', 'pwd', 'secret', 'token', 'key', 'credential', 'credentials',
        'authorization', 'cookie', 'session', 'sms', 'captcha', 'recovery',
    ];

    /**
     * @param array<string, mixed> $value
     * @param list<string> $extraKeys 小写字段名；工具登记的额外脱敏字段，按全名匹配
     *
     * @return array<string, mixed>
     */
    public function redactArray(array $value, array $extraKeys = []): array
    {
        $redacted = $this->redact($value, $extraKeys);
        if (!is_array($redacted)) {
            return [];
        }
        $clean = [];
        foreach ($redacted as $key => $item) {
            if (is_string($key)) {
                $clean[$key] = $item;
            }
        }

        return $clean;
    }

    /** @param list<string> $extraKeys */
    public function redact(mixed $value, array $extraKeys = []): mixed
    {
        if (is_string($value)) {
            return $this->redactText($value);
        }
        if (!is_array($value)) {
            return $value;
        }
        $clean = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && ($this->isSecretKey($key) || in_array(strtolower($key), $extraKeys, true))) {
                $clean[$key] = $item === null ? null : self::PLACEHOLDER;
                continue;
            }
            $clean[$key] = $this->redact($item, $extraKeys);
        }

        return $clean;
    }

    private function redactText(string $text): string
    {
        $text = preg_replace('/Bearer\s+[A-Za-z0-9._~+\/-]{8,}={0,2}/i', 'Bearer ' . self::PLACEHOLDER, $text) ?? $text;
        $text = preg_replace('/\b(?:sk|sks|whs|xoxb|ghp|pat|ak|rk)[-_][A-Za-z0-9_-]{8,}\b/', self::PLACEHOLDER, $text) ?? $text;
        $text = preg_replace('/\beyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\b/', self::PLACEHOLDER, $text) ?? $text;
        $text = preg_replace('/\b(?:AKIA|ASIA)[A-Z0-9]{16}\b/', self::PLACEHOLDER, $text) ?? $text;
        $text = preg_replace('/\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b/i', self::PLACEHOLDER, $text) ?? $text;
        $text = preg_replace('/\b1[3-9]\d{9}\b/', self::PLACEHOLDER, $text) ?? $text;
        $text = preg_replace('/\b\d{17}[\dXx]\b/', self::PLACEHOLDER, $text) ?? $text;

        return $text;
    }

    private function isSecretKey(string $key): bool
    {
        $snaked = preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $key);
        $words = preg_split('/[^a-zA-Z0-9]+/', strtolower(is_string($snaked) ? $snaked : $key), -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false) {
            return true;
        }
        foreach ($words as $word) {
            if (in_array($word, self::SECRET_WORDS, true)) {
                return true;
            }
        }

        return false;
    }
}
