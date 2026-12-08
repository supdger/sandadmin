<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Task;

use PHPUnit\Framework\TestCase;
use Sandadmin\Task\TaskCli;

final class TaskCliTest extends TestCase
{
    public function testEnvFileUsesHostDotenvInlineCommentSyntax(): void
    {
        $key = 'DB_LEGACY_SNOWFLAKE_MODE';
        $previous = getenv($key);
        $hadEnv = array_key_exists($key, $_ENV);
        $previousEnv = $_ENV[$key] ?? null;
        $dir = sys_get_temp_dir() . '/sand-task-cli-env-' . bin2hex(random_bytes(6));
        if (!mkdir($dir, 0700, true)) {
            self::fail('无法创建临时 env 测试目录');
        }
        try {
            file_put_contents($dir . '/.env', $key . "=leased # approved cutover\n");
            $method = new \ReflectionMethod(TaskCli::class, 'loadEnvFile');
            $method->setAccessible(true);
            $method->invoke(null, $dir . '/.env');

            self::assertSame('leased', getenv($key));
        } finally {
            if ($previous === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $previous);
            }
            if ($hadEnv) {
                $_ENV[$key] = $previousEnv;
            } else {
                unset($_ENV[$key]);
            }
            if (is_file($dir . '/.env')) {
                unlink($dir . '/.env');
            }
            if (is_dir($dir)) {
                rmdir($dir);
            }
        }
    }
}
