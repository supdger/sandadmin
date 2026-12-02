<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/**
 * 审计 changes 写前脱敏：纯函数，不读库、不读请求态。
 * 口令/密钥类键在任何模块都脱敏；姓名/邮箱/电话类键仅在用户上下文中脱敏，
 * 部门、岗位、角色、字典的 name 与公告标题、scope、fingerprint 不受影响。
 * actor_name/action_text/target_label 属安全审计证据链，不在此处理。
 */
final class AuditChangeRedactor
{
    public const PLACEHOLDER = '[已脱敏]';

    /** @var list<string> 口令/密钥类键名，精确匹配，不做自由文本正则 */
    private const SECRET_KEYS = [
        'password',
        'password_hash',
        'token',
        'secret',
        'api_key',
        'authorization',
        'cookie',
        'credential',
        'private_key',
        'access_key',
        'login_ticket',
        'sms_code',
        'captcha_answer',
        'recovery_code',
    ];

    /** @var list<string> 仅用户上下文脱敏的个人信息键名 */
    private const USER_PERSONAL_KEYS = [
        'nickname',
        'name',
        'email',
        'phone',
    ];

    /**
     * @param array<string, mixed> $changes 改前/改后差异
     *
     * @return array<string, mixed> 键形状与原数组一致，命中键的值替换为占位符，null 保持 null
     */
    public static function redact(string $module, string $targetType, array $changes): array
    {
        $isUserContext = $module === 'user' && $targetType === 'user';
        $redacted = [];
        foreach ($changes as $key => $value) {
            $hit = in_array($key, self::SECRET_KEYS, true)
                || ($isUserContext && in_array($key, self::USER_PERSONAL_KEYS, true));
            $redacted[$key] = $hit ? self::redactValue($value) : $value;
        }

        return $redacted;
    }

    private static function redactValue(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        if (is_array($value)) {
            if (array_key_exists('before', $value) || array_key_exists('after', $value)) {
                $diff = $value;
                if (array_key_exists('before', $diff) && $diff['before'] !== null) {
                    $diff['before'] = self::PLACEHOLDER;
                }
                if (array_key_exists('after', $diff) && $diff['after'] !== null) {
                    $diff['after'] = self::PLACEHOLDER;
                }

                return $diff;
            }

            return self::PLACEHOLDER;
        }

        return self::PLACEHOLDER;
    }
}
