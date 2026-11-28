<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 插件包 CLI 与验签文案读取。1.0 只有 zh_CN；key 缺失时返回 key 本身，
 * 不把英文 key 当用户提示交出去之前，调用方应先登记语言包条目。
 */
final class PackageText
{
    /** @param array<string, string> $replace {{name}} 占位替换表 */
    public static function message(string $key, array $replace = []): string
    {
        $messages = self::messages();
        $text = $messages[$key] ?? $key;
        if ($replace === []) {
            return $text;
        }
        $pairs = [];
        foreach ($replace as $name => $value) {
            $pairs['{{' . $name . '}}'] = $value;
        }

        return strtr($text, $pairs);
    }

    /** @return array<string, string> */
    private static function messages(): array
    {
        if (!is_file(dirname(__DIR__, 3) . '/resource/translations/zh_CN/package.php')) {
            return [];
        }
        $decoded = require dirname(__DIR__, 3) . '/resource/translations/zh_CN/package.php';
        if (!is_array($decoded)) {
            return [];
        }
        $messages = [];
        foreach ($decoded as $key => $text) {
            if (is_string($key) && is_string($text)) {
                $messages[$key] = $text;
            }
        }

        return $messages;
    }
}
