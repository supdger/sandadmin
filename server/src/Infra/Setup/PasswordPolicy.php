<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Setup;

use Sandadmin\Infra\Auth\WeakPasswordList;

/**
 * 安装时首位超级管理员的固定口令规则：至少 10 位且同时含字母和数字，
 * 并命中不得进入常用弱密码表。规则与 1.x 安装向导口径一致。
 */
final class PasswordPolicy
{
    private const MIN_LENGTH = 10;
    private const MAX_LENGTH = 128;

    public static function assertStrong(string $password, ?WeakPasswordList $weakPasswords): void
    {
        $length = strlen($password);
        if ($length < self::MIN_LENGTH) {
            throw new SetupException('管理员密码至少 10 位');
        }
        if ($length > self::MAX_LENGTH) {
            throw new SetupException('管理员密码不能超过 128 位');
        }
        if (preg_match('/[A-Za-z]/', $password) !== 1 || preg_match('/\d/', $password) !== 1) {
            throw new SetupException('管理员密码要同时包含字母和数字');
        }
        if ($weakPasswords !== null && $weakPasswords->isWeak($password)) {
            throw new SetupException('管理员密码太常见，请换一个');
        }
    }

    /**
     * 生成只在终端显示一次的初始口令。字符集包含符号，但生成算法保证
     * 至少一个字母与一个数字，始终满足 assertStrong 的固定规则。
     */
    public static function generate(): string
    {
        $letters = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ';
        $digits = '23456789';
        $symbols = '!@#$%^*()-_=+';
        $all = $letters . $digits . $symbols;
        $chars = [
            $letters[random_int(0, strlen($letters) - 1)],
            $digits[random_int(0, strlen($digits) - 1)],
        ];
        while (count($chars) < 18) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }
        for ($index = count($chars) - 1; $index > 0; $index--) {
            $swap = random_int(0, $index);
            $keep = $chars[$index];
            $chars[$index] = $chars[$swap];
            $chars[$swap] = $keep;
        }

        return implode('', $chars);
    }

    public static function loadWeakPasswords(string $serverRoot): ?WeakPasswordList
    {
        $path = $serverRoot . '/resource/security/weak-passwords.txt';
        if (!is_file($path)) {
            return null;
        }

        return WeakPasswordList::fromFile($path);
    }
}
