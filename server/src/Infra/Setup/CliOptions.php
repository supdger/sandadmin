<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Setup;

/**
 * 安装/升级 CLI 的最小选项解析：只接受 --name=value 与 --flag。
 * 值不进日志；口令类选项的读取与展示由调用方单独收口。
 */
final class CliOptions
{
    /**
     * @param list<string> $args
     * @return array<string, string|bool>
     */
    public static function parse(array $args): array
    {
        $parsed = [];
        foreach ($args as $arg) {
            if (preg_match('/^--([a-z0-9][a-z0-9\-]*)(?:=(.*))?$/', $arg, $match) !== 1) {
                throw new SetupException('无法识别的参数：' . $arg);
            }
            $parsed[$match[1]] = $match[2] ?? true;
        }

        return $parsed;
    }

    /** @param array<string, string|bool> $options */
    public static function readText(array $options, string $name, ?string $fallback = null): ?string
    {
        $value = $options[$name] ?? null;
        if (is_string($value)) {
            return $value;
        }

        return $fallback;
    }

    /** @param array<string, string|bool> $options */
    public static function hasFlag(array $options, string $name): bool
    {
        return ($options[$name] ?? false) === true;
    }

    /** @param array<string, string|bool> $options */
    public static function requireText(array $options, string $name): string
    {
        $value = self::readText($options, $name);
        if ($value === null || $value === '') {
            throw new SetupException('缺少必需参数 --' . $name);
        }

        return $value;
    }
}
