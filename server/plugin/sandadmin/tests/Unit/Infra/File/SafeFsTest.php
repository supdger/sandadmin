<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\File;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\File\SafeFs;
use Sandadmin\Infra\File\SafeFsException;
use Sandadmin\Tests\Support\FailMidwayStream;
use Sandadmin\Tests\Support\FileKit;

/**
 * SafeFs（M-03）负向用例集：目录穿越、软链逃出/跟随误删、编码绕过、
 * 根外拒绝、原子写权限位、跨根改名、失败回收上报；
 * 每个反例都必须被挡住，合法路径不得误伤。
 */
final class SafeFsTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = FileKit::scratchRoot();
        if (!mkdir($this->dir, 0755, true) && !is_dir($this->dir)) {
            self::fail('无法创建临时目录');
        }
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            FileKit::removeTree($this->dir);
            $this->dir = '';
        }
    }

    public function testWriteAndReadLegitFile(): void
    {
        $safe = $this->open('root');

        $safe->writeBytes('sub/dir/hello.txt', '内容-abc', 0644);

        self::assertFileExists($safe->root() . '/sub/dir/hello.txt');
        self::assertSame('内容-abc', file_get_contents($safe->root() . '/sub/dir/hello.txt'));
        self::assertSame('file', $safe->kind('sub/dir/hello.txt'));
        self::assertNull($safe->kind('sub/dir/missing.txt'));
        self::assertSame('dir', $safe->kind('sub/dir'));
    }

    public function testExplicitPermissionBits(): void
    {
        $safe = $this->open('root');
        $safe->writeBytes('a.txt', 'x', 0640);
        $safe->makeDir('deep', 0750);

        $filePerm = fileperms($safe->root() . '/a.txt');
        $dirPerm = fileperms($safe->root() . '/deep');
        self::assertIsInt($filePerm);
        self::assertIsInt($dirPerm);
        // 显式 chmod 生效，不依赖 umask 巧合
        self::assertSame(0640, $filePerm & 0777);
        self::assertSame(0750, $dirPerm & 0777);
    }

    public function testWriteStreamCopiesChunked(): void
    {
        $safe = $this->open('root');
        $payload = str_repeat('0123456789', 5000);
        $stream = fopen('php://temp', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, $payload);
        rewind($stream);

        $written = $safe->writeStream('big.bin', $stream, 0644);
        fclose($stream);

        self::assertSame(strlen($payload), $written);
        self::assertSame(strlen($payload), filesize($safe->root() . '/big.bin'));
    }

    public function testMoveWithinSucceeds(): void
    {
        $safe = $this->open('root');
        $safe->writeBytes('from.txt', 'x');

        $safe->moveWithin('from.txt', 'to.txt');

        self::assertFileDoesNotExist($safe->root() . '/from.txt');
        self::assertFileExists($safe->root() . '/to.txt');
    }

    public function testMoveToAcrossRootsSucceeds(): void
    {
        $from = $this->open('work');
        $to = $this->open('plugin');
        $from->writeBytes('staged/manifest.json', '{}');

        $from->moveTo($to, 'staged', 'sand-hello');
        // 跨根目录改名
        self::assertFileExists($to->root() . '/sand-hello/manifest.json');
        self::assertDirectoryDoesNotExist($from->root() . '/staged');
    }

    public function testRemoveTreeDeletesRealTree(): void
    {
        $safe = $this->open('root');
        $safe->writeBytes('tree/sub/file.txt', 'x');

        $safe->removeTree('tree');

        self::assertDirectoryDoesNotExist($safe->root() . '/tree');
    }

    public function testDotDotRejected(): void
    {
        $safe = $this->open('root');
        $this->expectException(SafeFsException::class);
        $this->expectExceptionMessageMatches('/\.\./');
        $safe->writeBytes('../escape.txt', 'x');
    }

    public function testNestedDotDotRejected(): void
    {
        $safe = $this->open('root');
        try {
            $safe->writeBytes('sub/../../escape.txt', 'x');
            self::fail('嵌套 .. 段未被拒绝');
        } catch (SafeFsException $error) {
            self::assertSame(SafeFsException::TRAVERSAL, $error->reason);
        }
        self::assertFileDoesNotExist($this->dir . '/escape.txt');
    }

    public function testAbsolutePathRejected(): void
    {
        $safe = $this->open('root');
        $this->expectException(SafeFsException::class);
        $safe->writeBytes('/etc/passwd-copy', 'x');
    }

    public function testDriveLetterRejected(): void
    {
        $safe = $this->open('root');
        $this->expectException(SafeFsException::class);
        $safe->writeBytes('C:/windows/system32/evil', 'x');
    }

    public function testBackslashVariantRejected(): void
    {
        $safe = $this->open('root');
        try {
            $safe->writeBytes('sub\\..\\..\\evil', 'x');
            self::fail('反斜杠变体未被拒绝');
        } catch (SafeFsException $error) {
            self::assertSame(SafeFsException::TRAVERSAL, $error->reason);
        }
    }

    public function testNulByteRejected(): void
    {
        $safe = $this->open('root');
        try {
            $safe->writeBytes("evil\0.txt", 'x');
            self::fail('NUL 字节未被拒绝');
        } catch (SafeFsException $error) {
            self::assertSame(SafeFsException::ENCODING_BYPASS, $error->reason);
        }
    }

    public function testPercentEncodedTraversalRejected(): void
    {
        $safe = $this->open('root');
        try {
            $safe->writeBytes('%2e%2e/escape.txt', 'x');
            self::fail('百分号编码穿越未被拒绝');
        } catch (SafeFsException $error) {
            self::assertSame(SafeFsException::ENCODING_BYPASS, $error->reason);
        }
    }

    public function testDoubleEncodedTraversalRejected(): void
    {
        $safe = $this->open('root');
        // %252e 解码一轮得 %2e，再一轮得 .：双重编码绕过与正写同罪
        try {
            $safe->writeBytes('%252e%252e/escape.txt', 'x');
            self::fail('双重编码穿越未被拒绝');
        } catch (SafeFsException $error) {
            self::assertSame(SafeFsException::ENCODING_BYPASS, $error->reason);
        }
    }

    public function testHarmlessPercentNameAccepted(): void
    {
        $safe = $this->open('root');
        // 100% 不是合法编码三联，解码不变，不得误伤
        $safe->writeBytes('100%-off.txt', 'x');
        self::assertFileExists($safe->root() . '/100%-off.txt');
    }

    public function testWriteThroughSymlinkedDirRejected(): void
    {
        $outside = $this->dir . '/outside';
        mkdir($outside, 0755, true);
        $safe = $this->open('root');
        self::assertTrue(symlink($outside, $safe->root() . '/linked'));

        try {
            $safe->writeBytes('linked/evil.txt', 'x');
            self::fail('经软链目录写入未被拒绝');
        } catch (SafeFsException $error) {
            self::assertSame(SafeFsException::SYMLINK, $error->reason);
        }
        self::assertFileDoesNotExist($outside . '/evil.txt');
    }

    public function testWriteOntoSymlinkFileRejected(): void
    {
        $outside = $this->dir . '/outside.txt';
        file_put_contents($outside, 'keep');
        $safe = $this->open('root');
        self::assertTrue(symlink($outside, $safe->root() . '/link.txt'));

        try {
            $safe->writeBytes('link.txt', 'evil');
            self::fail('写入符号链接未被拒绝');
        } catch (SafeFsException $error) {
            self::assertSame(SafeFsException::SYMLINK, $error->reason);
        }
        self::assertSame('keep', file_get_contents($outside));
    }

    public function testMiddleSymlinkComponentRejectedEvenInsideRoot(): void
    {
        // 链接指向根内也算拒绝：任一级是符号链接即拒，不看指向哪里
        $safe = $this->open('root');
        $safe->makeDir('real', 0755);
        self::assertTrue(symlink($safe->root() . '/real', $safe->root() . '/alias'));

        try {
            $safe->writeBytes('alias/file.txt', 'x');
            self::fail('根内中间级软链未被拒绝');
        } catch (SafeFsException $error) {
            self::assertSame(SafeFsException::SYMLINK, $error->reason);
        }
    }

    public function testRemoveTreeNeverFollowsSymlinks(): void
    {
        // 1d M3 事故形态：树里混着指向根外的软链，删除只能解链，
        // 根外目标一个字节都不能少
        $outside = $this->dir . '/outside';
        mkdir($outside, 0755, true);
        file_put_contents($outside . '/keep.txt', 'stay');
        $safe = $this->open('root');
        $safe->writeBytes('tree/sub/file.txt', 'x');
        self::assertTrue(symlink($outside, $safe->root() . '/tree/dir-link'));
        self::assertTrue(symlink($outside . '/keep.txt', $safe->root() . '/tree/file-link'));
        self::assertTrue(symlink($this->dir . '/missing', $safe->root() . '/tree/dangling'));

        $safe->removeTree('tree');

        self::assertDirectoryDoesNotExist($safe->root() . '/tree');
        self::assertDirectoryExists($outside);
        self::assertSame('stay', file_get_contents($outside . '/keep.txt'));
    }

    public function testRemoveTreeOnSymlinkTargetRejected(): void
    {
        // 删除目标路径中间级是软链：拒绝，绝不跟随出去删根外内容
        $outside = $this->dir . '/outside';
        mkdir($outside . '/sub', 0755, true);
        file_put_contents($outside . '/sub/keep.txt', 'stay');
        $safe = $this->open('root');
        self::assertTrue(symlink($outside, $safe->root() . '/linked'));

        try {
            $safe->removeTree('linked/sub');
            self::fail('经软链中间级删除未被拒绝');
        } catch (SafeFsException $error) {
            self::assertSame(SafeFsException::SYMLINK, $error->reason);
        }
        self::assertSame('stay', file_get_contents($outside . '/sub/keep.txt'));
    }

    public function testRemoveTreeOnLinkItselfOnlyUnlinks(): void
    {
        $target = $this->dir . '/target';
        mkdir($target, 0755, true);
        file_put_contents($target . '/keep.txt', 'stay');
        $safe = $this->open('root');
        self::assertTrue(symlink($target, $safe->root() . '/link'));

        $safe->removeTree('link');

        self::assertFalse(is_link($safe->root() . '/link'));
        self::assertSame('stay', file_get_contents($target . '/keep.txt'));
    }

    public function testMoveSymlinkRejected(): void
    {
        $safe = $this->open('root');
        $safe->writeBytes('real.txt', 'x');
        self::assertTrue(symlink($safe->root() . '/real.txt', $safe->root() . '/link.txt'));

        try {
            $safe->moveWithin('link.txt', 'moved.txt');
            self::fail('移动符号链接未被拒绝');
        } catch (SafeFsException $error) {
            self::assertSame(SafeFsException::SYMLINK, $error->reason);
        }
    }

    public function testRemoveTreeGuardedRejectsOutsideRoot(): void
    {
        $safe = $this->open('root');
        $outside = $this->dir . '/outside';
        mkdir($outside, 0755, true);

        try {
            SafeFs::removeTreeGuarded($outside, [$safe->root()]);
            self::fail('根外删除未被拒绝');
        } catch (SafeFsException $error) {
            self::assertSame(SafeFsException::OUTSIDE_ROOT, $error->reason);
        }
        self::assertDirectoryExists($outside);
    }

    public function testMoveGuardedCrossRootRejectsSymlinkSource(): void
    {
        $work = $this->open('work');
        $plugin = $this->open('plugin');
        $outside = $this->dir . '/outside';
        mkdir($outside, 0755, true);
        self::assertTrue(symlink($outside, $work->root() . '/staged-x'));

        try {
            SafeFs::moveGuarded($work->root() . '/staged-x', $plugin->root() . '/app', [$work->root()], [$plugin->root()]);
            self::fail('软链源跨根改名未被拒绝');
        } catch (SafeFsException $error) {
            self::assertSame(SafeFsException::SYMLINK, $error->reason);
        }
    }

    public function testCaseInsensitiveRootBinding(): void
    {
        // 大小写归一判定：候选路径与登记根仅大小写不同仍按根内处理
        // （语义对齐 macOS 开发机与 Linux 生产），实际落点按 realpath 定型根
        $safe = $this->open('root');
        $safe->writeBytes('a.txt', 'x');
        $upper = strtoupper($safe->root());

        try {
            SafeFs::removeTreeGuarded($upper . '/missing.txt', [$safe->root()]);
        } catch (SafeFsException $error) {
            self::assertNotSame(
                SafeFsException::OUTSIDE_ROOT,
                $error->reason,
                '仅大小写不同的拼写不应判根外',
            );
        }
        // 合法文件未被误伤
        self::assertFileExists($safe->root() . '/a.txt');
    }

    public function testAtomicWriteLeavesNoTempResidue(): void
    {
        $safe = $this->open('root');
        $safe->writeBytes('done.txt', str_repeat('x', 100000));

        $leftovers = glob($safe->root() . '/.tmp-*');
        self::assertSame([], $leftovers === false ? [] : $leftovers);
        self::assertSame(100000, filesize($safe->root() . '/done.txt'));
    }

    public function testOverwrittenFileNeverTruncatedMidway(): void
    {
        // 唯一名临时文件 + rename 落位：并发写同一目标不互相截断，
        // 任一时刻读到的要么是完整旧版要么是完整新版
        $safe = $this->open('root');
        $safe->writeBytes('shared.txt', str_repeat('a', 5000));
        $safe->writeBytes('shared.txt', str_repeat('b', 5000));

        $content = file_get_contents($safe->root() . '/shared.txt');
        self::assertIsString($content);
        self::assertTrue(
            $content === str_repeat('a', 5000) || $content === str_repeat('b', 5000),
            '读到截断的半成品',
        );
        self::assertSame(str_repeat('b', 5000), $content);
    }

    public function testWriteFailureCleansTemp(): void
    {
        // 可读但中途失败的流：第一块真实写入临时文件后第二次读取返回 false，
        // 覆盖「临时文件已创建、已写部分内容之后失败」的回收路径
        FailMidwayStream::register();
        $stream = fopen(FailMidwayStream::SCHEME . '://x', 'rb');
        self::assertIsResource($stream);
        $safe = $this->open('root');

        try {
            $safe->writeStream('fail.bin', $stream);
            self::fail('中途失败的流写入未被拒绝');
        } catch (SafeFsException $error) {
            self::assertSame(SafeFsException::WRITE_FAILED, $error->reason);
        } finally {
            fclose($stream);
        }

        $leftovers = glob($safe->root() . '/.tmp-*');
        self::assertSame([], $leftovers === false ? [] : $leftovers, '中途失败后临时文件必须回收');
        self::assertFileDoesNotExist($safe->root() . '/fail.bin');
    }

    public function testWriteStreamMaxBytesHardCutoff(): void
    {
        // 实际字节硬切断：源长度超过上限即中止，不越过上限、不落位、不留临时文件
        $safe = $this->open('root');
        $stream = fopen('php://temp', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, str_repeat('z', 10000));
        rewind($stream);

        try {
            $safe->writeStream('capped.bin', $stream, 0644, 9000);
            self::fail('超过字节上限的写入未被硬切断');
        } catch (SafeFsException $error) {
            self::assertSame(SafeFsException::SIZE_EXCEEDED, $error->reason);
        } finally {
            fclose($stream);
        }

        self::assertFileDoesNotExist($safe->root() . '/capped.bin');
        $leftovers = glob($safe->root() . '/.tmp-*');
        self::assertSame([], $leftovers === false ? [] : $leftovers, '硬切断后临时文件必须回收');
    }

    public function testWriteStreamWithinMaxBytesPasses(): void
    {
        // 上限内合法写入不得误伤；正好踩线的长度也允许（超一块才切断）
        $safe = $this->open('root');
        foreach ([4000, 5000] as $index => $length) {
            $stream = fopen('php://temp', 'w+b');
            self::assertIsResource($stream);
            fwrite($stream, str_repeat('z', $length));
            rewind($stream);
            $written = $safe->writeStream('ok' . $index . '.bin', $stream, 0644, 5000);
            fclose($stream);
            self::assertSame($length, $written);
            self::assertSame($length, filesize($safe->root() . '/ok' . $index . '.bin'));
        }
    }

    public function testRemoveTreeFailureReportedNotSwallowed(): void
    {
        $safe = $this->open('root');
        // 删除登记根本身必须显式拒绝，而不是静默成功
        try {
            $safe->removeTree('.');
            self::fail('删除登记根未被拒绝');
        } catch (SafeFsException $error) {
            self::assertNotSame('', $error->getMessage());
        }
    }

    private function open(string $sub): SafeFs
    {
        return SafeFs::open($this->dir . '/' . $sub);
    }
}
