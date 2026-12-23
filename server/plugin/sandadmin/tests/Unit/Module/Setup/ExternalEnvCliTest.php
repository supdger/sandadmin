<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Setup;

use PHPUnit\Framework\TestCase;

/** 只有外置 .env 时，受控运维 CLI 也要能装配完整数据库配置。 */
final class ExternalEnvCliTest extends TestCase
{
    public function testIdNodeLoadsDatabaseSettingsFromExternalEnvFile(): void
    {
        $envFile = tempnam(sys_get_temp_dir(), 'sand-external-env-');
        self::assertIsString($envFile);
        file_put_contents($envFile, "DB_HOST=127.0.0.1\nDB_PORT=5432\nDB_NAME=app\nDB_USER=app\nDB_PASSWORD=\n");
        try {
            $process = proc_open(
                [PHP_BINARY, 'plugin/sandadmin/bin/id-node.php', 'status'],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 6),
                ['PATH' => (string) getenv('PATH'), 'SANDADMIN_ENV_FILE' => $envFile],
            );
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            $code = proc_close($process);
        } finally {
            unlink($envFile);
        }

        // 测试配置没有发号登记库，预期停在业务层拒绝，而不是配置装载阶段崩溃。
        self::assertStringNotContainsString('缺少必需的环境变量', $output);
        self::assertStringContainsString('id-node 操作', $output);
        self::assertSame(1, $code, $output);
    }
}
