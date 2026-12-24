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

    public function testWriterReopensRecreatedFileAfterExternalRotation(): void
    {
        $handler = new SizeRotatingFileHandler($this->dir . '/app.log', 5, Logger::DEBUG, 65536);
        $logger = new Logger('test');
        $logger->pushHandler($handler);

        $logger->info('first-worker-line');
        $current = $handler->getUrl();
        if (!is_string($current)) {
            self::fail('滚动日志当前路径不可用');
        }
        $before = stat($current);
        if (!is_array($before)) {
            self::fail('滚动日志当前路径 stat 不可用');
        }
        $archive = preg_replace('/\.log$/', '.000001.log', $current);
        if (!is_string($archive)) {
            self::fail('滚动日志归档路径不可用');
        }

        $worker = <<<'PHP'
rename($argv[1], $argv[2]);
file_put_contents($argv[1], "replacement-worker-line\n");
PHP;
        $process = proc_open(
            [PHP_BINARY, '-r', $worker, $current, $archive],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            self::fail('外部轮转进程未能启动');
        }
        $deadline = microtime(true) + 3;
        $running = true;
        do {
            $status = proc_get_status($process);
            $running = $status['running'];
            if (!$running) {
                break;
            }
            usleep(1000);
        } while (microtime(true) < $deadline);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        $exitCode = proc_close($process);

        $cached = stat($current);
        if (!is_array($cached) || $cached['ino'] !== $before['ino']) {
            self::markTestSkipped('PHP stat 缓存行为不可用，无法复现跨进程 inode 复判');
        }

        $logger->info('second-worker-line');
        $handler->close();

        self::assertFalse($running);
        self::assertSame(0, $exitCode);
        $archiveText = file_get_contents($archive);
        $currentText = file_get_contents($current);
        self::assertIsString($archiveText);
        self::assertIsString($currentText);
        self::assertStringContainsString('first-worker-line', $archiveText);
        self::assertStringNotContainsString('second-worker-line', $archiveText);
        self::assertStringContainsString('replacement-worker-line', $currentText);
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

    public function testRotationByOneHandlerDoesNotLetAnotherHandlerGrowArchive(): void
    {
        $path = $this->dir . '/app.log';
        $firstHandler = new SizeRotatingFileHandler($path, 5, Logger::DEBUG, 65536);
        $secondHandler = new SizeRotatingFileHandler($path, 5, Logger::DEBUG, 65536);
        $first = new Logger('first');
        $second = new Logger('second');
        $first->pushHandler($firstHandler);
        $second->pushHandler($secondHandler);

        $first->info('first-before-rotation');
        $second->info(str_repeat('b', 50000));
        $second->info(str_repeat('c', 50000));
        $first->info('first-after-rotation');
        $firstHandler->close();
        $secondHandler->close();

        $current = $firstHandler->getUrl();
        self::assertIsString($current);
        $archive = (string) preg_replace('/\.log$/', '.000001.log', $current);
        $archiveText = file_get_contents($archive);
        $currentText = file_get_contents($current);
        self::assertIsString($archiveText);
        self::assertIsString($currentText);
        self::assertStringContainsString('first-before-rotation', $archiveText);
        self::assertStringNotContainsString('first-after-rotation', $archiveText);
        self::assertStringContainsString('first-after-rotation', $currentText);
    }

    public function testFreshHandlerReservesRetentionSlotBeforeCreatingTodaysFile(): void
    {
        $handler = new SizeRotatingFileHandler($this->dir . '/app.log', 2, Logger::DEBUG, 65536);
        $logger = new Logger('test');
        $logger->pushHandler($handler);
        $current = $handler->getUrl();
        self::assertIsString($current);
        $older = $this->dir . '/app-2020-01-01.log';
        $newer = $this->dir . '/app-2020-01-02.log';
        file_put_contents($older, "older\n");
        file_put_contents($newer, "newer\n");
        touch($older, time() - 200);
        touch($newer, time() - 100);

        $logger->info('fresh-current-file');
        $handler->close();

        self::assertFileDoesNotExist($older);
        self::assertFileExists($newer);
        self::assertFileExists($current);
        self::assertCount(2, glob($this->dir . '/app-*.log') ?: []);
    }

    public function testConcurrentProcessesKeepFileCountAndTotalBytesBounded(): void
    {
        $autoload = dirname(__DIR__, 6) . '/vendor/autoload.php';
        $logPath = $this->dir . '/app.log';
        $worker = <<<'PHP'
require $argv[1];
$handler = new Sandadmin\Infra\Log\SizeRotatingFileHandler($argv[2], 3, 100, 65536);
$logger = new Monolog\Logger('worker');
$logger->pushHandler($handler);
for ($i = 0; $i < 12; ++$i) {
    $logger->info(str_repeat('x', 12000));
}
$handler->close();
PHP;
        $processes = [];
        for ($workerIndex = 0; $workerIndex < 4; ++$workerIndex) {
            $process = proc_open(
                [PHP_BINARY, '-r', $worker, $autoload, $logPath],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            self::assertIsResource($process);
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            $processes[] = $process;
        }
        foreach ($processes as $process) {
            self::assertSame(0, proc_close($process));
        }

        $files = glob($this->dir . '/app-*.log') ?: [];
        self::assertNotEmpty($files);
        self::assertLessThanOrEqual(3, count($files));
        $total = 0;
        foreach ($files as $file) {
            $size = filesize($file);
            self::assertIsInt($size);
            self::assertLessThanOrEqual(65536, $size, $file);
            $total += $size;
        }
        self::assertLessThanOrEqual(3 * 65536, $total);
    }
}
