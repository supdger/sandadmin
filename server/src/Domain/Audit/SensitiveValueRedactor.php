<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/**
 * 值内容脱敏段：即使调用方把凭据放进普通备注键，也按内容形态再过滤一遍；
 * 同时把 CR/LF 转成可见转义，防日志注入。
 */
final class SensitiveValueRedactor implements AuditRedactionStage
{
    public function redactArray(array $payload): array
    {
        $redacted = [];
        foreach ($payload as $key => $value) {
            $redacted[$key] = $this->redactNested($value);
        }

        return $redacted;
    }

    public function redactText(string $text): string
    {
        $text = preg_replace('/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?-----END [A-Z ]*PRIVATE KEY-----/is', SensitiveKeyRedactor::PLACEHOLDER, $text) ?? $text;
        $text = preg_replace('/\b[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\b/', SensitiveKeyRedactor::PLACEHOLDER, $text) ?? $text;
        $text = preg_replace('/(?i)\b(bearer\s+)[A-Za-z0-9._~+\/=-]{8,}/', '$1' . SensitiveKeyRedactor::PLACEHOLDER, $text) ?? $text;
        // Cookie/Authorization 头常含多个分号分段或空格，整行都是凭据材料，不能只盖第一段。
        $text = preg_replace_callback(
            '/(?i)(\b(?:cookie|set-cookie|authorization|x-api-key)\s*:\s*)([^\r\n]+)/',
            static function (array $match): string {
                $prefix = $match[1];
                $value = $match[2];
                $alreadyMasked = str_starts_with($value, SensitiveKeyRedactor::PLACEHOLDER)
                    || str_starts_with($value, 'Bearer ' . SensitiveKeyRedactor::PLACEHOLDER);

                return $alreadyMasked ? $match[0] : $prefix . SensitiveKeyRedactor::PLACEHOLDER;
            },
            $text,
        ) ?? $text;
        // JSON 文本里的 "password":"..." 形状不能被普通 key=value 规则漏掉。
        $text = preg_replace_callback(
            '/(?i)("(?:[^"\\\\]*(?:password|passwd|pwd|token|secret|api[_-]?key|cookie|authorization|session|totp|otp|private[_ -]?key)[^"\\\\]*)"\s*:\s*")((?:\\\\.|[^"\\\\])*)(")/',
            static function (array $match): string {
                $prefix = $match[1];
                $value = $match[2];
                $suffix = $match[3];
                if (str_starts_with($value, SensitiveKeyRedactor::PLACEHOLDER)) {
                    return $match[0];
                }

                return $prefix . SensitiveKeyRedactor::PLACEHOLDER . $suffix;
            },
            $text,
        ) ?? $text;
        $text = preg_replace_callback(
            '/(?i)((?:password|passwd|pwd|token|secret|api[_-]?key|cookie|authorization|session|totp|otp|private[_ -]?key)\s*[:=]\s*)((?:"[^"\r\n&;,]*")|(?:[^\r\n&;,]+))/',
            static function (array $match): string {
                $prefix = $match[1];
                $value = $match[2];
                $unquoted = trim($value, '"');
                if (str_starts_with($unquoted, SensitiveKeyRedactor::PLACEHOLDER)) {
                    return $match[0];
                }
                if (str_starts_with($value, '"') && str_ends_with($value, '"')) {
                    return $prefix . '"' . SensitiveKeyRedactor::PLACEHOLDER . '"';
                }

                return $prefix . SensitiveKeyRedactor::PLACEHOLDER;
            },
            $text,
        ) ?? $text;

        return strtr($text, ["\r" => '\\r', "\n" => '\\n']);
    }

    private function redactNested(mixed $value): mixed
    {
        if (is_string($value)) {
            return $this->redactText($value);
        }
        if (!is_array($value)) {
            return $value;
        }

        return $this->redactArray($value);
    }
}
