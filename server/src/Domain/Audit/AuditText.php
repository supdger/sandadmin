<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/** 审计文本域值：标识类字段拒绝控制字符，防止日志注入与上下文伪造。 */
final class AuditText
{
    public static function requirePresent(string $value, string $field, int $maxLength): string
    {
        if (trim($value) === '') {
            throw new \InvalidArgumentException($field . ' 不能为空');
        }
        if (mb_strlen($value) > $maxLength) {
            throw new \InvalidArgumentException($field . ' 长度不能超过 ' . $maxLength);
        }
        self::rejectControls($value, $field);

        return $value;
    }

    public static function rejectControls(string $value, string $field): void
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new \InvalidArgumentException($field . ' 不能包含控制字符');
        }
    }
}
