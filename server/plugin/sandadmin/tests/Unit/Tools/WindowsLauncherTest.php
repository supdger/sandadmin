<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

/**
 * Windows 启动器（server/windows.php，开发专用入口）的生成脚本契约：
 * runtime 可外置在宿主树外，autoload 必须嵌 server 根绝对路径；
 * proc_open 用数组命令，路径含空格不依赖手工 quoting。
 * 静态断言加模板插值仿真，不把模板抽进 src。
 */
final class WindowsLauncherTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function testGeneratedScriptUsesAbsoluteAutoloadInsteadOfRuntimeRelativePath(): void
    {
        $source = $this->source();
        self::assertStringNotContainsString("'../../vendor/autoload.php'", $source);
        self::assertStringContainsString("var_export(__DIR__ . '/vendor/autoload.php', true)", $source);
    }

    public function testGeneratedScriptIsParseableWithSpaceContainingPath(): void
    {
        $script = $this->renderTemplate('D:\\server root\\vendor\\autoload.php');
        self::assertStringContainsString(
            'require_once ' . var_export('D:\\server root\\vendor\\autoload.php', true) . ';',
            $script,
            'var_export 转义字面量求值后必须原样还原含空格与反斜杠的路径',
        );
        self::assertStringNotContainsString('__DIR__', $script);

        $file = sys_get_temp_dir() . '/sand-winlauncher-' . bin2hex(random_bytes(6)) . '.php';
        $this->files[] = $file;
        file_put_contents($file, $script);

        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-l', $file],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertNotFalse($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), is_string($output) ? $output : '');
    }

    public function testProcessCommandUsesArrayForm(): void
    {
        $source = $this->source();
        self::assertStringContainsString('array_merge([PHP_BINARY], $processFiles)', $source);
        self::assertStringNotContainsString('PHP_BINARY . \'"', $source, '不得再退回字符串拼接命令');
        self::assertMatchesRegularExpression('/proc_open\(\$command\b/', $source);
    }

    private function source(): string
    {
        $source = file_get_contents(dirname(__DIR__, 6) . '/server/windows.php');
        self::assertIsString($source);

        return $source;
    }

    /**
     * 按 heredoc 插值语义仿真 write_process_file 的模板展开：
     * 先替换生成期变量，再把 \$ 还原成运行期 $。
     */
    private function renderTemplate(string $autoloadFile): string
    {
        $source = $this->source();
        if (preg_match('/\$fileContent = <<<EOF\n(.*?)\nEOF;/s', $source, $match) !== 1) {
            self::fail('windows.php 缺少进程脚本 heredoc 模板');
        }
        $template = $match[1];
        $template = strtr($template, [
            '$processParam' => 'demo',
            '$configParam' => "config('process')['demo']",
            '$autoloadFile' => var_export($autoloadFile, true),
        ]);

        return str_replace('\\$', '$', $template);
    }
}
