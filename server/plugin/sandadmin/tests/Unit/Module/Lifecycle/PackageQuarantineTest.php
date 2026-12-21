<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Lifecycle;

use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Module\Lifecycle\PackageQuarantine;

/** 插件上传包流式隔离测试：合法 ZIP、.phar/.so 拒绝、非 ZIP 魔数拒绝、单包/总空间超限。 */
final class PackageQuarantineTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sand-quarantine-test-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            foreach (glob($this->dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($this->dir);
        }
    }

    public function testValidZipStreamedToQuarantineWithNonExecutableMode(): void
    {
        $bytes = "PK\x03\x04hello-zip-content";
        $stream = $this->streamOf($bytes);
        $quarantine = new PackageQuarantine($this->dir, 1024, 4096);

        $result = $quarantine->ingestStream('sand-ai.zip', $stream);
        fclose($stream);

        self::assertTrue($result['ok']);
        self::assertSame(hash('sha256', $bytes), $result['sha256']);
        self::assertSame(strlen($bytes), $result['size_bytes']);
        self::assertFileExists($result['path']);
        self::assertSame(0600, fileperms($result['path']) & 0777);
    }

    public function testRejectsCompiledExtensionsAndJsonPayload(): void
    {
        $quarantine = new PackageQuarantine($this->dir, 1024, 4096);

        foreach (['evil.phar', 'native.so'] as $name) {
            $stream = $this->streamOf("PK\x03\x04anything");
            $res = $quarantine->ingestStream($name, $stream);
            fclose($stream);
            self::assertFalse($res['ok']);
            self::assertSame(403, $res['status']);
            self::assertSame(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, $res['code']);
        }

        $jsonStream = $this->streamOf('{"code":"flow"}');
        $jsonRes = $quarantine->ingestStream('fake.zip', $jsonStream);
        fclose($jsonStream);
        self::assertFalse($jsonRes['ok']);
        self::assertSame(422, $jsonRes['status']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID, $jsonRes['code']);
    }

    public function testRejectsOversizedFileAndQuotaExceeded(): void
    {
        $quarantine = new PackageQuarantine($this->dir, 16, 24);

        $tooBig = $this->streamOf("PK\x03\x04" . str_repeat('a', 20));
        $res = $quarantine->ingestStream('big.zip', $tooBig);
        fclose($tooBig);
        self::assertFalse($res['ok']);
        self::assertSame(413, $res['status']);
        self::assertSame(ErrorCodeRegistry::FILE_TOO_LARGE, $res['code']);

        // 写入 14 字节成功，再写 14 字节超出 24 字节总配额
        $first = $this->streamOf("PK\x03\x04" . str_repeat('x', 10));
        $ok = $quarantine->ingestStream('one.zip', $first);
        fclose($first);
        self::assertTrue($ok['ok']);

        $second = $this->streamOf("PK\x03\x04" . str_repeat('y', 10));
        $quotaHit = $quarantine->ingestStream('two.zip', $second);
        fclose($second);
        self::assertFalse($quotaHit['ok']);
        self::assertSame(413, $quotaHit['status']);
        self::assertSame(ErrorCodeRegistry::FILE_TOO_LARGE, $quotaHit['code']);
    }

    /** @return resource */
    private function streamOf(string $bytes)
    {
        $stream = fopen('php://temp', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }
}
