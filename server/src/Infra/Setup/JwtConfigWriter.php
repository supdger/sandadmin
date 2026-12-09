<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Setup;

/**
 * JWT 会话密钥写入器：access 与 refresh 必须各自独立、现场随机生成。
 * 已有人工/容器配置时只接管仍是官方占位符的文件，绝不覆盖既有密钥。
 */
final class JwtConfigWriter
{
    public static function needsWrite(string $targetFile): bool
    {
        if (!is_file($targetFile)) {
            return true;
        }
        $content = file_get_contents($targetFile);
        if (!is_string($content)) {
            return true;
        }
        if (self::usesEnvironment($targetFile)) {
            return false;
        }

        return !self::hasStrongSecrets($content);
    }

    public static function usesEnvironment(string $targetFile): bool
    {
        $content = is_file($targetFile) ? file_get_contents($targetFile) : false;

        return is_string($content) && str_contains($content, "env('JWT_ACCESS_SECRET_KEY'") && str_contains($content, "env('JWT_REFRESH_SECRET_KEY'");
    }

    public static function assertEnvironment(): void
    {
        $access = getenv('JWT_ACCESS_SECRET_KEY');
        $refresh = getenv('JWT_REFRESH_SECRET_KEY');
        if (!is_string($access) || strlen($access) < 32 || !is_string($refresh) || strlen($refresh) < 32) {
            throw new SetupException('JWT_ACCESS_SECRET_KEY 与 JWT_REFRESH_SECRET_KEY 都要至少 32 字节');
        }
        if ($access === $refresh) {
            throw new SetupException('JWT access 与 refresh 密钥必须不同');
        }
    }

    private static function hasStrongSecrets(string $content): bool
    {
        $access = self::readSecret($content, 'access_secret_key');
        $refresh = self::readSecret($content, 'refresh_secret_key');

        return $access !== null && $refresh !== null && $access !== $refresh
            && strlen($access) >= 32 && strlen($refresh) >= 32
            && !str_contains($access, '__JWT_') && !str_contains($refresh, '__JWT_');
    }

    private static function readSecret(string $content, string $field): ?string
    {
        if (preg_match("~'" . $field . "'\s*=>\s*'([^']*)'~", $content, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    private static function replaceSecret(string $content, string $field, string $secret, string $targetFile): string
    {
        $updated = preg_replace(
            "~'" . $field . "'\s*=>\s*'[^']*'~",
            "'" . $field . "' => '" . $secret . "'",
            $content,
            1,
            $count,
        );
        if (!is_string($updated) || $count !== 1) {
            throw new SetupException('JWT 配置字段缺失或重复，拒绝自动覆盖：' . $targetFile . ' / ' . $field);
        }

        return $updated;
    }

    /** @return bool true 表示本次生成并写入；false 表示文件已是用户/容器配置 */
    public static function write(string $templateFile, string $targetFile): bool
    {
        $content = is_file($targetFile) ? file_get_contents($targetFile) : false;
        if (!is_string($content)) {
            $content = file_get_contents($templateFile);
            if (!is_string($content)) {
                throw new SetupException('JWT 配置模板不可读：' . $templateFile);
            }
        }
        if (self::usesEnvironment($targetFile) || self::hasStrongSecrets($content)) {
            return false;
        }

        $access = bin2hex(random_bytes(32));
        $refresh = bin2hex(random_bytes(32));
        $content = self::replaceSecret($content, 'access_secret_key', $access, $targetFile);
        $content = self::replaceSecret($content, 'refresh_secret_key', $refresh, $targetFile);

        $parent = dirname($targetFile);
        if (!is_dir($parent) && !mkdir($parent, 0700, true) && !is_dir($parent)) {
            throw new SetupException('无法创建 JWT 配置目录：' . $parent);
        }
        $temporary = $targetFile . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($temporary, $content, LOCK_EX) === false) {
            throw new SetupException('无法写入临时 JWT 配置：' . $temporary);
        }
        chmod($temporary, 0600);
        if (!rename($temporary, $targetFile)) {
            @unlink($temporary);
            throw new SetupException('无法写入 JWT 配置：' . $targetFile);
        }
        chmod($targetFile, 0600);

        return true;
    }
}
