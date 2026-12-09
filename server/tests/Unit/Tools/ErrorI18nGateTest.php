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
        mkdir($this->dir . '/server/src/Contract/Build', 0o700, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->dir);
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }
            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($dir);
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

    public function testScannerIgnoresAuditTextButKeepsApiErrorText(): void
    {
        file_put_contents(
            $this->dir . '/server/src/Application/Error/Fake.php',
            <<<'PHP_FIXTURE'
<?php
$this->audit->record(
    $actor,
    '创建了用户',
);
$verb = '停用了用户';
$this->audit->record($actor, 'user', 'update', $verb);
throw new \RuntimeException('接口错误');
PHP_FIXTURE
        );

        $found = errorI18nScan($this->dir);

        self::assertSame(["'接口错误'" => 1], $found['server/src/Application/Error/Fake.php'] ?? []);
    }

    public function testScannerIgnoresMultilineErrorLogText(): void
    {
        file_put_contents(
            $this->dir . '/server/src/Application/Error/Fake.php',
            <<<'PHP_FIXTURE'
<?php
error_log(
    '运行时初始化失败',
    3,
);
PHP_FIXTURE
        );

        $found = errorI18nScan($this->dir);

        self::assertArrayNotHasKey('server/src/Application/Error/Fake.php', $found);
    }

    public function testScannerKeepsApiErrorTextAfterErrorLogOnSameLine(): void
    {
        file_put_contents(
            $this->dir . '/server/src/Application/Error/Fake.php',
            <<<'PHP_FIXTURE'
<?php
error_log('日志中文'); throw new \RuntimeException('接口错误');
PHP_FIXTURE
        );

        $found = errorI18nScan($this->dir);

        self::assertSame(["'接口错误'" => 1], $found['server/src/Application/Error/Fake.php'] ?? []);
    }

    public function testScannerIgnoresOnlyGlobalErrorLogCalls(): void
    {
        file_put_contents(
            $this->dir . '/server/src/Application/Error/Fake.php',
            <<<'PHP_FIXTURE'
<?php
error_log('全局日志中文');
\error_log('根命名空间日志中文');
$service->error_log('对象接口错误');
$service?->error_log('空安全接口错误');
Service::error_log('静态接口错误');
Foo\error_log('命名空间接口错误');
\Foo\error_log('限定命名空间接口错误');
PHP_FIXTURE
        );

        $found = errorI18nScan($this->dir);

        self::assertSame([
            "'对象接口错误'" => 1,
            "'空安全接口错误'" => 1,
            "'静态接口错误'" => 1,
            "'命名空间接口错误'" => 1,
            "'限定命名空间接口错误'" => 1,
        ], $found['server/src/Application/Error/Fake.php'] ?? []);
    }

    public function testErrorLogCalleeRejectsDeclarationAndInstantiation(): void
    {
        $tokens = token_get_all(<<<'PHP_FIXTURE'
<?php
function error_log($message) {}
new error_log('构造参数');
PHP_FIXTURE);
        $openIndexes = [];
        foreach ($tokens as $index => $token) {
            if ($token === '(') {
                $openIndexes[] = $index;
            }
        }

        self::assertCount(2, $openIndexes);
        self::assertFalse(isErrorLogCall($tokens, $openIndexes[0]));
        self::assertFalse(isErrorLogCall($tokens, $openIndexes[1]));
    }

    public function testScannerFlagsErrorLogCallWhenAliasImportShadowsIt(): void
    {
        file_put_contents(
            $this->dir . '/server/src/Application/Error/Fake.php',
            <<<'PHP_FIXTURE'
<?php
use function strval as error_log;
return error_log('接口错误');
PHP_FIXTURE
        );

        $found = errorI18nScan($this->dir);

        self::assertSame(["'接口错误'" => 1], $found['server/src/Application/Error/Fake.php'] ?? []);
    }

    public function testScannerFlagsErrorLogCallWhenFileDeclaresErrorLog(): void
    {
        file_put_contents(
            $this->dir . '/server/src/Application/Error/Fake.php',
            <<<'PHP_FIXTURE'
<?php
function error_log(string $message): string
{
    return $message;
}
return error_log('接口错误');
PHP_FIXTURE
        );

        $found = errorI18nScan($this->dir);

        self::assertSame(["'接口错误'" => 1], $found['server/src/Application/Error/Fake.php'] ?? []);
    }

    public function testScannerFlagsReferenceReturningErrorLogDeclarationDefault(): void
    {
        file_put_contents(
            $this->dir . '/server/src/Application/Error/Fake.php',
            <<<'PHP_FIXTURE'
<?php
function &error_log($message = '接口错误')
{
    return $message;
}
PHP_FIXTURE
        );

        $found = errorI18nScan($this->dir);

        self::assertSame(["'接口错误'" => 1], $found['server/src/Application/Error/Fake.php'] ?? []);
    }

    public function testScannerStillSkipsFullyQualifiedAndUnshadowedErrorLog(): void
    {
        file_put_contents(
            $this->dir . '/server/src/Application/Error/Shadowed.php',
            <<<'PHP_FIXTURE'
<?php
use function strval as error_log;
\error_log('中文日志');
PHP_FIXTURE
        );
        file_put_contents(
            $this->dir . '/server/src/Application/Error/Plain.php',
            <<<'PHP_FIXTURE'
<?php
error_log('中文日志');
PHP_FIXTURE
        );

        $found = errorI18nScan($this->dir);

        self::assertArrayNotHasKey('server/src/Application/Error/Shadowed.php', $found);
        self::assertArrayNotHasKey('server/src/Application/Error/Plain.php', $found);
    }

    public function testScannerIgnoresContractBuildHeaderText(): void
    {
        file_put_contents(
            $this->dir . '/server/src/Contract/Build/Fake.php',
            "<?php\n\$header = '本文件由工具生成，请勿手改；源哈希: sha256:test';\n",
        );

        $found = errorI18nScan($this->dir);

        self::assertArrayNotHasKey('server/src/Contract/Build/Fake.php', $found);
    }

    public function testScannerIgnoresAuditStartupValidationText(): void
    {
        mkdir($this->dir . '/server/src/Application/Audit', 0o700, true);
        file_put_contents(
            $this->dir . '/server/src/Application/Audit/AuditConfig.php',
            "<?php\nthrow new \\InvalidArgumentException('审计配置非法');\n",
        );
        file_put_contents(
            $this->dir . '/server/src/Application/Audit/AuditStartPreflight.php',
            "<?php\nthrow new \\RuntimeException('审计配置必须返回数组');\n",
        );
        file_put_contents(
            $this->dir . '/server/src/Application/Error/Fake.php',
            "<?php\nthrow new \\RuntimeException('接口错误');\n",
        );

        $found = errorI18nScan($this->dir);

        self::assertArrayNotHasKey('server/src/Application/Audit/AuditConfig.php', $found);
        self::assertArrayNotHasKey('server/src/Application/Audit/AuditStartPreflight.php', $found);
        self::assertSame(["'接口错误'" => 1], $found['server/src/Application/Error/Fake.php'] ?? []);
    }

    public function testBaselineRejectsAddedOrRaisedLiteralCounts(): void
    {
        $problems = errorI18nBaselineExpansions(
            ['a.php' => ["'旧文案'" => 2, "'新文案'" => 1]],
            ['a.php' => ["'旧文案'" => 1]],
            '拒绝扩大基线',
        );

        self::assertCount(2, $problems);
        self::assertStringContainsString('旧文案', $problems[0]);
        self::assertStringContainsString('新文案', $problems[1]);
    }

    public function testTargetBaselineRejectsNewLiteralAndRaisedCount(): void
    {
        $base = $this->dir . '/base.json';
        $candidate = $this->dir . '/candidate.json';
        file_put_contents($base, json_encode(['a.php' => ["'旧文案'" => 1]], JSON_UNESCAPED_UNICODE));
        file_put_contents($candidate, json_encode(['a.php' => ["'旧文案'" => 2, "'新文案'" => 1]], JSON_UNESCAPED_UNICODE));

        $problems = errorI18nShrink($candidate, $base);

        self::assertCount(2, $problems);
        self::assertStringContainsString('基线放宽 a.php', $problems[0]);
        self::assertStringContainsString('旧文案', $problems[0]);
        self::assertStringContainsString('新文案', $problems[1]);
    }

    public function testMalformedBaselineFailsClosed(): void
    {
        $base = $this->dir . '/broken.json';
        file_put_contents($base, '{broken');

        $this->expectException(\InvalidArgumentException::class);
        errorI18nLoadBaseline($base);
    }


    public function testTargetScanRejectsNewLiteralAndRaisedCount(): void
    {
        $baseRoot = $this->dir . '/base-tree';
        mkdir($baseRoot . '/server/src/Application/Error', 0o700, true);
        file_put_contents(
            $baseRoot . '/server/src/Application/Error/Fake.php',
            "<?php\nthrow new \\RuntimeException('旧文案');\n",
        );
        file_put_contents(
            $this->dir . '/server/src/Application/Error/Fake.php',
            "<?php\nthrow new \\RuntimeException('旧文案');\nthrow new \\RuntimeException('旧文案');\nthrow new \\RuntimeException('新文案');\n",
        );

        $problems = errorI18nScanShrink($this->dir, $baseRoot);

        self::assertCount(2, $problems);
        self::assertStringContainsString('相对目标分支新增硬编码中文接口文案', $problems[0]);
        self::assertStringContainsString('旧文案', $problems[0]);
        self::assertStringContainsString('新文案', $problems[1]);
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
        self::assertNotContains(dirname(__DIR__, 4) . '/server/src/Task/TaskCli.php', $files);
    }

}
