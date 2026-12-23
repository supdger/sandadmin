<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Log;

use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Log\SizeRotatingFileHandler;

/** 容量安全阀：单文件有字节上限，滚动文件总数也有硬上限。 */
final class SizeRotatingFileHandlerTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/size-log-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }
        rmdir($this->dir);
    }

    public function testRotationKeepsFileSizesAndCountBounded(): void
    {
        $handler = new SizeRotatingFileHandler($this->dir . '/app.log', 2, Logger::DEBUG, 65536);
        $logger = new Logger('test');
        $logger->pushHandler($handler);

        for ($i = 0; $i < 5; ++$i) {
            $logger->info(str_repeat('x', 40000));
        }
        $handler->close();

        $files = glob($this->dir . '/app-*.log') ?: [];
        self::assertCount(2, $files);
        $total = 0;
        foreach ($files as $file) {
            $size = filesize($file);
            self::assertIsInt($size);
            self::assertLessThanOrEqual(65536, $size, $file);
            $total += $size;
        }
        self::assertLessThanOrEqual(2 * 65536, $total);
    }

    public function testSingleOversizedRecordIsTruncatedToHardLimit(): void
    {
        $handler = new SizeRotatingFileHandler($this->dir . '/app.log', 2, Logger::DEBUG, 65536);
        $logger = new Logger('test');
        $logger->pushHandler($handler);

        $logger->info(str_repeat('x', 70000));
        $handler->close();

        $files = glob($this->dir . '/app-*.log') ?: [];
        self::assertCount(1, $files);
        $size = filesize($files[0]);
        self::assertIsInt($size);
        self::assertLessThanOrEqual(65536, $size);
    }

    public function testWriterReopensCurrentFileAfterAnotherWorkerRotates(): void
    {
        $handler = new SizeRotatingFileHandler($this->dir . '/app.log', 5, Logger::DEBUG, 65536);
        $logger = new Logger('test');
        $logger->pushHandler($handler);

        $logger->info('first-worker-line');
        $current = $handler->getUrl();
        self::assertIsString($current);
        $archive = preg_replace('/\.log$/', '.000001.log', $current);
        self::assertIsString($archive);
        self::assertTrue(rename($current, $archive));

        $logger->info('second-worker-line');
        $handler->close();

        $archiveText = file_get_contents($archive);
        $currentText = file_get_contents($current);
        self::assertIsString($archiveText);
        self::assertIsString($currentText);
        self::assertStringContainsString('first-worker-line', $archiveText);
        self::assertStringNotContainsString('second-worker-line', $archiveText);
        self::assertStringContainsString('second-worker-line', $currentText);
    }

    public function testSameTimePruneKeepsHigherSequence(): void
    {
        $handler = new SizeRotatingFileHandler($this->dir . '/app.log', 3, Logger::DEBUG, 65536);
        $logger = new Logger('test');
        $logger->pushHandler($handler);
        $current = $handler->getUrl();
        self::assertIsString($current);
        $archiveOf = static fn (int $sequence): string => (string) preg_replace(
            '/\.log$/',
            sprintf('.%06d.log', $sequence),
            $current,
        );
        file_put_contents($archiveOf(1), "older\n");
        file_put_contents($archiveOf(2), "newer\n");
        $sameTime = time() - 60;
        touch($archiveOf(1), $sameTime);
        touch($archiveOf(2), $sameTime);

        $logger->info('seed-current-file');
        $logger->info(str_repeat('x', 70000));
        $handler->close();

        self::assertFileDoesNotExist($archiveOf(1));
        self::assertFileExists($archiveOf(2));
        self::assertFileExists($archiveOf(3));
    }
}
