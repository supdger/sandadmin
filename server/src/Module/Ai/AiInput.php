<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Sandadmin\Application\Error\ErrorText;

/** SandAI 输入校验；所有不可信值在进入仓储前先收敛类型。 */
final class AiInput
{
    /** @param array<string, mixed> $body */
    public static function text(array $body, string $key, int $maxLength, bool $required = true): ?string
    {
        $value = $body[$key] ?? null;
        if ($value === null || $value === '') {
            if ($required) {
                throw AiModuleException::invalid([$key => [ErrorText::detail('field_required')]]);
            }
            return null;
        }
        if (!is_string($value)) {
            throw AiModuleException::invalid([$key => [ErrorText::detail('field_format_invalid')]]);
        }
        $value = trim($value);
        if ($value === '' || mb_strlen($value) > $maxLength || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $value) === 1) {
            throw AiModuleException::invalid([$key => [ErrorText::detail('length_limit_exceeded')]]);
        }

        return $value;
    }

    /** @param array<string, mixed> $body */
    public static function snowflake(array $body, string $key): int
    {
        $value = $body[$key] ?? null;
        if (!is_string($value) && !is_int($value)) {
            throw AiModuleException::invalid([$key => [ErrorText::detail('integer_format_invalid')]]);
        }
        $text = (string) $value;
        if (!self::snowflakeTextValid($text)) {
            throw AiModuleException::invalid([$key => [ErrorText::detail('integer_format_invalid')]]);
        }

        return (int) $text;
    }

    public static function pathId(string $value, string $key): int
    {
        if (!self::snowflakeTextValid($value)) {
            throw AiModuleException::invalid([$key => [ErrorText::detail('integer_format_invalid')]]);
        }

        return (int) $value;
    }

    /** @param array<string, mixed> $body */
    public static function status(array $body): int
    {
        $value = $body['status'] ?? 1;
        if (is_int($value)) {
            $status = $value;
        } elseif (is_string($value) && preg_match('/^[12]$/', $value) === 1) {
            $status = (int) $value;
        } else {
            throw AiModuleException::invalid(['status' => [ErrorText::detail('status_invalid')]]);
        }
        if (!in_array($status, [1, 2], true)) {
            throw AiModuleException::invalid(['status' => [ErrorText::detail('status_invalid')]]);
        }

        return $status;
    }

    /** @param array<string, mixed> $body */
    public static function version(array $body): int
    {
        $value = $body['version'] ?? null;
        if (is_int($value)) {
            $version = $value;
        } elseif (is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/', $value) === 1) {
            $version = (int) $value;
        } else {
            throw AiModuleException::invalid(['version' => [ErrorText::detail('integer_format_invalid')]]);
        }
        if ($version < 1) {
            throw AiModuleException::invalid(['version' => [ErrorText::detail('integer_format_invalid')]]);
        }

        return $version;
    }

    /** @param array<string, mixed> $query */
    public static function limit(array $query, int $default = 20): int
    {
        $value = $query['limit'] ?? $default;
        if (!is_int($value) && !is_string($value)) {
            return $default;
        }
        $limit = (int) $value;

        return max(1, min(50, $limit));
    }

    /** @param array<string, mixed> $query */
    public static function cursor(array $query): ?int
    {
        $value = $query['cursor'] ?? null;
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $text = (string) $value;
        if ($text === '') {
            return null;
        }
        if (!self::snowflakeTextValid($text)) {
            throw AiModuleException::invalid(['cursor' => [ErrorText::detail('cursor_format_invalid')]]);
        }

        return (int) $text;
    }

    private static function snowflakeTextValid(string $text): bool
    {
        if (preg_match('/^[1-9][0-9]{0,18}$/', $text) !== 1) {
            return false;
        }

        return strlen($text) < 19 || strcmp($text, (string) PHP_INT_MAX) <= 0;
    }
}
