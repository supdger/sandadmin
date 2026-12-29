<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf;

/** 压测/演练审计产物脱敏：凭据只能以 <redacted> 形状进入日志、JSON 或 Markdown。 */
final class Redactor
{
    /** @param array<string,mixed> $data @return array<string,mixed> */
    public static function data(array $data): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            $result[(string) $key] = self::value($value, (string) $key);
        }

        return $result;
    }

    public static function string(string $value): string
    {
        $value = preg_replace('/\b(pgsql|postgres(?:ql)?|mysql|mysql84|mysqli):\/\/[^\s\/?#@]+(?::[^\s\/?#@]+)?@/i', '$1://<redacted>@', $value) ?? $value;
        $value = preg_replace('/\b(sandadmin_session=)[0-9a-f]{16,}\b/i', '$1<redacted>', $value) ?? $value;
        $value = preg_replace('/(?<![A-Za-z0-9])(session[_-]?cookie|password|passwd|token|secret|db[_-]?url|dsn)(\s*[=:]\s*)([^\s,;]+)/i', '$1$2<redacted>', $value) ?? $value;
        $value = preg_replace('/\b(Cookie\s*:\s*)([^\r\n]+)/i', '$1<redacted>', $value) ?? $value;

        return $value;
    }

    private static function value(mixed $value, string $key): mixed
    {
        if (is_string($value)) {
            if (preg_match('/password|passwd|cookie|token|secret|db[_-]?url|dsn/i', $key) === 1) {
                return '<redacted>';
            }

            return self::string($value);
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $childKey => $childValue) {
                $result[$childKey] = self::value($childValue, is_string($childKey) ? $childKey : $key);
            }

            return $result;
        }

        return $value;
    }
}
