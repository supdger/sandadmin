<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Cli;

use PHPUnit\Framework\TestCase;

/** 启动与发布脚本的动态输出必须进统一 CLI 脱敏收口。 */
final class OutputConvergenceTest extends TestCase
{
    public function testBootstrapGuardsDoNotWriteExceptionMessagesDirectly(): void
    {
        foreach ($this->listBootstrapFiles() as $file) {
            $source = self::readSource($file);

            self::assertStringContainsString('(new CliOutput($redactor))->error', $source, $file);
            self::assertStringNotContainsString('throw $error;', $source, $file);
            self::assertDoesNotMatchRegularExpression('/fwrite\s*\(\s*STDERR[^\n]*getMessage\s*\(/', $source, $file);
        }
    }

    public function testBootstrapGuardsRethrowSameTypeSanitizedExceptions(): void
    {
        $expected = [
            'app/bootstrap/ContractIntegrityGuard.php' => ['throw new RuntimeException($message, $error->getCode());'],
            'app/bootstrap/IdGeneratorGuard.php' => ['throw new SnowflakeConfigException($message, $error->getCode());'],
            'app/bootstrap/LogRetentionGuard.php' => ['throw new LogRetentionException($message, $error->getCode());'],
            'app/bootstrap/ProductionDebugGuard.php' => ['throw new RuntimeException($message, $error->getCode());'],
            'app/bootstrap/SiteOriginGuard.php' => [
                'throw new InvalidArgumentException($message, $error->getCode());',
                'throw new RuntimeException($message, $error->getCode());',
            ],
            'app/bootstrap/WeakPasswordGuard.php' => ['throw new WeakPasswordException($message, $error->getCode());'],
        ];

        foreach ($expected as $file => $needles) {
            $source = self::readSource($file);
            foreach ($needles as $needle) {
                self::assertStringContainsString($needle, $source, $file);
            }
            self::assertStringNotContainsString('new $', $source, $file);
        }
    }

    public function testSandPublishDynamicOutputUsesCliOutput(): void
    {
        $source = self::readSource('support/sand-publish.php');

        self::assertStringContainsString('$output->error', $source);
        self::assertStringContainsString('$output->line', $source);
        self::assertStringNotContainsString('fwrite(STDOUT', $source);
        self::assertDoesNotMatchRegularExpression('/fwrite\s*\(\s*STDERR[^\n]*(?:\$message|getMessage\s*\()/', $source);
    }

    public function testSupportBootstrapWarningsUseCliOutput(): void
    {
        $source = self::readSource('support/bootstrap.php');

        self::assertStringContainsString('$cliOutput->line($log)', $source);
        self::assertStringNotContainsString('echo $log', $source);
    }

    /** @return list<string> */
    private function listBootstrapFiles(): array
    {
        return [
            'app/bootstrap/ContractIntegrityGuard.php',
            'app/bootstrap/IdGeneratorGuard.php',
            'app/bootstrap/LogRetentionGuard.php',
            'app/bootstrap/ProductionDebugGuard.php',
            'app/bootstrap/SiteOriginGuard.php',
            'app/bootstrap/WeakPasswordGuard.php',
        ];
    }

    private static function readSource(string $path): string
    {
        $source = file_get_contents(dirname(__DIR__, 4) . '/' . $path);
        self::assertIsString($source);

        return $source;
    }
}
