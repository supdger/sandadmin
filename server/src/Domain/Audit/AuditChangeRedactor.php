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

    /**
     * @var list<string> 凭据键紧凑名单：键名小写并剔除全部非字母数字后精确命中即脱敏。
     * 与 TaskDispatcher::FORBIDDEN_KEYS 同族，另补本会话历史上已脱敏的口令/验证码类键。
     */
    private const SECRET_KEYS_COMPACT = [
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
        'passwordhash',
        'loginticket',
        'smscode',
        'captchaanswer',
        'recoverycode',
    ];

    /**
     * @var list<string> 凭据核心词：键名按非字母数字与驼峰边界切词后，任一词命中即脱敏。
     * 用于覆盖 old_password/new_password/access_token/refresh_token/client_secret 这类复合键。
     * 宁严勿宽：key/token/session 等词命中面较大，password_changed_time、public_key、
     * session_id 这类非秘密元数据会被一并脱敏——审计 changes 只是排障补充明细，
     * 误脱敏的代价低于漏脱敏凭据，属有意取舍。fingerprint/kid 不含核心词，不受影响。
     */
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
     * @return array<string, mixed> 顶层键集合与原数组一致；命中键的值里，
     *         只有含 before/after 的 diff 数组保留键形状（before/after 分别换占位符），
     *         其他数组与标量整体替换为占位符；null 保持 null
     */
    public static function redact(string $module, string $targetType, array $changes): array
    {
        $isUserContext = $module === 'user' && $targetType === 'user';
        $redacted = [];
        foreach ($changes as $key => $value) {
            // 数字字符串键在 PHP 数组里会是 int，先统一转字符串再识别
            $hit = self::isSecretKey((string) $key)
                || ($isUserContext && in_array($key, self::USER_PERSONAL_KEYS, true));
            $redacted[$key] = $hit ? self::redactValue($value) : $value;
        }

        return $redacted;
    }

    /**
     * 凭据键识别：大小写不敏感。先剔除全部非字母数字做紧凑精确匹配
     * （覆盖 apikey/appsecret/passwordhash 这类无分隔写法），
     * 再按非字母数字与驼峰边界切词做核心词匹配（覆盖 old_password、
     * access_token、client_secret、accessToken 这类复合键）。
     */
    private static function isSecretKey(string $key): bool
    {
        $lower = strtolower($key);
        $compact = preg_replace('/[^a-z0-9]/', '', $lower);
        if (is_string($compact) && $compact !== '' && in_array($compact, self::SECRET_KEYS_COMPACT, true)) {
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
