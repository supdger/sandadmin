<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Setup;

use Sandadmin\Application\Error\ErrorText;

/**
 * 首次网页安装一次性令牌门禁：仅在未安装态生成 0600 权限文件
 * server/runtime/setup.token，装完立即销毁。
 */
final class SetupToken
{
    private const TOKEN_PATTERN = '/\A[0-9a-f]{64}\z/';

    public static function path(string $serverRoot, ?SetupLayout $layout = null): string
    {
        return ($layout ?? SetupLayout::fromServerRoot($serverRoot))->setupTokenPath();
    }

    /**
     * 确保未安装实例存在一次性令牌；已存在合法令牌时复用，避免多 worker 互相覆盖。
     */
    public static function ensure(string $serverRoot, ?SetupLayout $layout = null): string
    {
        $path = self::path($serverRoot, $layout);
        $existing = self::read($serverRoot, $layout);
        if ($existing !== null) {
            return $existing;
        }
        $runtime = dirname($path);
        if (!is_dir($runtime) && !@mkdir($runtime, 0775, true) && !is_dir($runtime)) {
            throw new \RuntimeException(ErrorText::detail('setup_directory_create_failed', ['directory' => 'runtime']));
        }
        $token = bin2hex(random_bytes(32));
        $temporary = $path . '.tmp-' . bin2hex(random_bytes(8));
        $oldUmask = umask(0077);
        try {
            $handle = @fopen($temporary, 'xb');
            if ($handle === false) {
                throw new \RuntimeException(ErrorText::detail('setup_temp_write_failed'));
            }
            try {
                if (fwrite($handle, $token . "\n") === false) {
                    throw new \RuntimeException(ErrorText::detail('setup_temp_write_failed'));
                }
            } finally {
                fclose($handle);
            }
            @chmod($temporary, 0600);
            if (!@rename($temporary, $path)) {
                throw new \RuntimeException(ErrorText::detail('setup_file_replace_failed'));
            }
        } catch (\Throwable $error) {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
            throw $error;
        } finally {
            umask($oldUmask);
        }

        return $token;
    }

    public static function read(string $serverRoot, ?SetupLayout $layout = null): ?string
    {
        $path = self::path($serverRoot, $layout);
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw)) {
            return null;
        }
        $token = trim($raw);

        return preg_match(self::TOKEN_PATTERN, $token) === 1 ? $token : null;
    }

    public static function verify(string $serverRoot, #[\SensitiveParameter] string $candidate, ?SetupLayout $layout = null): bool
    {
        $expected = self::read($serverRoot, $layout);
        if ($expected === null) {
            return false;
        }
        $actual = trim($candidate);
        if ($actual === '') {
            return false;
        }

        return hash_equals($expected, $actual);
    }

    public static function destroy(string $serverRoot, ?SetupLayout $layout = null): void
    {
        $path = self::path($serverRoot, $layout);
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
