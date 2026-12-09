<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Setup;

/**
 * .env 写入器：以仓内 .env.example 为模板，只替换安装期确定的键；
 * 真实文件 0600、原子改名，避免半截配置被进程读到。
 */
final class EnvFileWriter
{
    /** @param array<string, string> $values */
    public static function write(string $templateFile, string $targetFile, array $values): void
    {
        $template = file($templateFile, FILE_IGNORE_NEW_LINES);
        if ($template === false) {
            throw new SetupException('.env 模板不可读：' . $templateFile);
        }
        $written = [];
        $lines = [];
        foreach ($template as $line) {
            if (preg_match('/^\s*#?\s*([A-Z][A-Z0-9_]*)\s*=/', $line, $match) === 1 && array_key_exists($match[1], $values)) {
                $key = $match[1];
                $lines[] = $key . '=' . self::quote($values[$key]);
                $written[$key] = true;
                continue;
            }
            $lines[] = $line;
        }
        foreach ($values as $key => $value) {
            if (!isset($written[$key])) {
                $lines[] = $key . '=' . self::quote($value);
            }
        }
        $parent = dirname($targetFile);
        if (!is_dir($parent) && !mkdir($parent, 0700, true) && !is_dir($parent)) {
            throw new SetupException('无法创建配置目录：' . $parent);
        }
        $temporary = $targetFile . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($temporary, implode("\n", $lines) . "\n", LOCK_EX) === false) {
            throw new SetupException('无法写入临时配置：' . $temporary);
        }
        chmod($temporary, 0600);
        if (!rename($temporary, $targetFile)) {
            @unlink($temporary);
            throw new SetupException('无法写入配置文件：' . $targetFile);
        }
        chmod($targetFile, 0600);
    }

    private static function quote(string $value): string
    {
        if ($value === '') {
            return "''";
        }
        if (preg_match('/^[A-Za-z0-9_@%+=:,.\/\-]+$/', $value) === 1) {
            return $value;
        }

        return '"' . str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $value) . '"';
    }
}
