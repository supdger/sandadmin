<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 4) . '/tools/check-error-i18n.php';

final class ErrorI18nGateTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/error_i18n_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/server/src/Application/Error', 0o700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/server/src/Application/Error/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir . '/server/src/Application/Error');
        rmdir($this->dir . '/server/src/Application');
        rmdir($this->dir . '/server/src');
        rmdir($this->dir . '/server');
        rmdir($this->dir);
    }

    public function testScannerFindsChineseStringLiteralButNotComment(): void
    {
        file_put_contents(
            $this->dir . '/server/src/Application/Error/Fake.php',
            "<?php\n// '注释里的中文不算'\n\$message = '硬编码提示';\n",
        );

        $found = errorI18nScan($this->dir);

        self::assertSame(["'硬编码提示'" => 1], $found['server/src/Application/Error/Fake.php'] ?? []);
    }

    public function testRepositoryGatePassesWithCurrentBaseline(): void
    {
        $script = dirname(__DIR__, 4) . '/tools/check-error-i18n.php';
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $output, $code);

        self::assertSame(0, $code, implode("\n", $output));
        self::assertStringContainsString('PASS 错误码语言包覆盖完整', implode("\n", $output));
    }

    public function testScannerFindsInterpolatedAndHeredocChinese(): void
    {
        file_put_contents(
            $this->dir . '/server/src/Application/Error/Fake.php',
            <<<'PHP_FIXTURE'
<?php
$name = 'x';
$a = "{$name} 必须为字符串";
$b = <<<TXT
{$name} 不能这样写
TXT;
PHP_FIXTURE
        );

        $found = errorI18nScan($this->dir);
        $literals = array_keys($found['server/src/Application/Error/Fake.php'] ?? []);

        self::assertTrue(array_reduce($literals, static fn (bool $carry, string $literal): bool => $carry || str_contains($literal, '必须为字符串'), false));
        self::assertTrue(array_reduce($literals, static fn (bool $carry, string $literal): bool => $carry || str_contains($literal, '不能这样写'), false));
    }

    public function testScanSurfaceCoversQueryInputAndServiceErrors(): void
    {
        $files = errorI18nSurfaceFiles(dirname(__DIR__, 4));
        self::assertContains(dirname(__DIR__, 4) . '/server/src/Infra/Db/Query/ListQuery.php', $files);
        self::assertContains(dirname(__DIR__, 4) . '/server/src/Module/Org/OrgInput.php', $files);
        self::assertContains(dirname(__DIR__, 4) . '/server/src/Module/Menu/MenuService.php', $files);
    }

}
