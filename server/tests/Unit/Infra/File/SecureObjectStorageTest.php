<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\File;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\File\FileException;
use Sandadmin\Domain\File\FileVisibility;
use Sandadmin\Domain\File\ObjectKey;
use Sandadmin\Application\File\FileObjectHttp;
use Sandadmin\Infra\File\LocalFileStorage;
use Sandadmin\Infra\File\S3ObjectStorage;
use Sandadmin\Infra\File\S3StorageConfig;
use Sandadmin\Infra\File\TemporaryUrlSigner;
use Sandadmin\Tests\Support\FakeFileRepository;
use Sandadmin\Tests\Support\FakeS3Transport;
use Sandadmin\Tests\Support\FileKit;

final class SecureObjectStorageTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = FileKit::scratchRoot();
    }

    protected function tearDown(): void
    {
        FileKit::removeTree($this->root);
    }

    public function testObjectKeyRejectsTraversalEncodingAndMissingOrgPrefix(): void
    {
        foreach (['../x', 'org/1/../x', 'org/1/%2e%2e/x', 'org/1\\x', 'abc', 'org/0/x', 'org/1//x', 'org/1/.hidden/x', 'org/1/org/2/x', '1/x'] as $bad) {
            try {
                ObjectKey::parse($bad);
                self::fail("对象键 {$bad} 应拒绝");
            } catch (\InvalidArgumentException $error) {
                self::assertInstanceOf(\InvalidArgumentException::class, $error);
            }
        }
        $key = ObjectKey::mint(7);
        self::assertSame(7, $key->orgId);
        self::assertMatchesRegularExpression('/\Aorg\/7\/[a-f0-9]{32}\z/', $key->value);
    }

    public function testLocalStoragePrefixesOrgAndRejectsCrossOrganizationKey(): void
    {
        $storage = LocalFileStorage::open($this->root, 1);
        $stream = FileKit::stream('safe');
        $key = $storage->write($stream);
        fclose($stream);

        self::assertMatchesRegularExpression('/\Aorg\/1\/[a-f0-9]{32}\z/', $key);
        self::assertTrue($storage->exists($key));
        try {
            $storage->read('org/2/' . str_repeat('a', 32));
            self::fail('跨组织键应拒绝');
        } catch (FileException $error) {
            self::assertSame(403, $error->status);
        }
    }

    public function testLocalStorageReadsLegacyFlatKeyButNeverWritesIt(): void
    {
        $storage = LocalFileStorage::open($this->root, 1, new TemporaryUrlSigner(str_repeat('s', 32)));
        $legacy = str_repeat('a', 32);
        self::assertNotFalse(file_put_contents($this->root . DIRECTORY_SEPARATOR . $legacy, 'legacy-export'));

        self::assertTrue($storage->exists($legacy));
        $stream = $storage->read($legacy);
        self::assertSame('legacy-export', stream_get_contents($stream));
        fclose($stream);
        try {
            $storage->temporaryUrl($legacy, new \DateTimeImmutable('+60 seconds', new \DateTimeZone('UTC')));
            self::fail('旧扁平键不能再签临时下载地址');
        } catch (FileException $error) {
            self::assertSame(500, $error->status);
        }
        $storage->delete($legacy);
        self::assertFalse($storage->exists($legacy));
    }

    public function testLocalStorageRejectsSymlinkObjectPath(): void
    {
        if (!function_exists('symlink')) {
            self::markTestSkipped('当前平台无 symlink');
        }
        $storage = LocalFileStorage::open($this->root, 1);
        $stream = FileKit::stream('seed');
        $storage->write($stream);
        fclose($stream);
        $link = $this->root . DIRECTORY_SEPARATOR . 'org' . DIRECTORY_SEPARATOR . '1' . DIRECTORY_SEPARATOR . 'linked';
        if (!is_dir(dirname($link))) {
            mkdir(dirname($link), 0700, true);
        }
        self::assertTrue(symlink('/etc/passwd', $link));

        try {
            $stream = $storage->read('org/1/linked');
            fclose($stream);
            self::fail('读取符号链接对象路径应拒绝');
        } catch (FileException $error) {
            self::assertSame(500, $error->status);
        }

        $stream = FileKit::stream('attack');
        try {
            $storage->put('org/1/linked', $stream);
            self::fail('符号链接对象路径应拒绝');
        } catch (FileException $error) {
            self::assertSame(500, $error->status);
        } finally {
            fclose($stream);
        }
    }

    public function testTemporaryUrlSignatureBindsKeyAndExpiry(): void
    {
        $signer = new TemporaryUrlSigner(str_repeat('s', 32));
        $storage = LocalFileStorage::open($this->root, 1, $signer, '/download');
        $stream = FileKit::stream('safe');
        $key = $storage->write($stream);
        fclose($stream);
        $now = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        $url = $storage->temporaryUrl($key, $now->modify('+60 seconds'));
        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $expires = is_numeric($query['expires'] ?? null) ? (int) $query['expires'] : 0;
        $signature = is_string($query['signature'] ?? null) ? $query['signature'] : '';
        $signedKey = is_string($query['key'] ?? null) ? $query['key'] : '';

        self::assertSame($key, $signedKey);
        self::assertTrue($signer->verify($signedKey, $expires, $signature, $now));
        self::assertFalse($signer->verify('org/1/' . str_repeat('b', 32), $expires, $signature, $now));
        self::assertFalse($signer->verify($signedKey, $expires, $signature, $now->modify('+61 seconds')));
    }

    public function testSignedObjectDownloadRejectsExpiredTamperedDeletedAndCrossOrgUrl(): void
    {
        $signer = new TemporaryUrlSigner(str_repeat('s', 32));
        $storage = LocalFileStorage::open($this->root, 1, $signer, '/download');
        $repository = new FakeFileRepository();
        $uploads = FileKit::uploads($storage, $repository);
        $stream = FileKit::stream('signed-text');
        $record = $uploads->upload($stream, null, 'note.txt', FileVisibility::Private, null, 1);
        fclose($stream);
        $files = FileKit::service($repository, $storage);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $url = $files->temporaryUrl($record, $now->modify('+60 seconds'));
        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $outcome = FileObjectHttp::download($storage, $signer, $files, 1, $query, 'req-1');
        self::assertSame(200, $outcome['status']);
        $file = $outcome['file'] ?? null;
        self::assertIsArray($file);
        self::assertSame('note.txt', $file['name']);
        self::assertSame('signed-text', stream_get_contents($file['stream']));
        fclose($file['stream']);

        $expiredUrl = $files->temporaryUrl($record, $now->modify('-1 seconds'));
        $expiredQuery = [];
        parse_str((string) parse_url($expiredUrl, PHP_URL_QUERY), $expiredQuery);
        $expired = FileObjectHttp::download($storage, $signer, $files, 1, $expiredQuery, 'req-1');
        self::assertSame(403, $expired['status']);

        $tampered = $query;
        $tampered['key'] = 'org/1/' . str_repeat('b', 32);
        $rejected = FileObjectHttp::download($storage, $signer, $files, 1, $tampered, 'req-1');
        self::assertSame(403, $rejected['status']);

        self::assertTrue($repository->softDelete($record->id));
        $deleted = FileObjectHttp::download($storage, $signer, $files, 1, $query, 'req-1');
        self::assertSame(404, $deleted['status']);

        $crossOrg = FileObjectHttp::download($storage, $signer, $files, 2, $query, 'req-1');
        self::assertSame(403, $crossOrg['status']);
    }

    public function testForgedExtensionAndMagicBytesAreRejected(): void
    {
        $storage = FileKit::storage($this->root);
        $uploads = FileKit::uploads($storage, new FakeFileRepository());
        $pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
        $stream = FileKit::stream($pdf);
        try {
            $uploads->upload($stream, null, 'forged.png', FileVisibility::Private, null, 1);
            self::fail('伪造后缀与文件头不一致应拒绝');
        } catch (FileException $error) {
            self::assertSame('FILE_TYPE_NOT_ALLOWED', $error->errorCode);
        } finally {
            fclose($stream);
        }
    }

    public function testTextValidationScansWholeFileAndAllowsSplitUtf8(): void
    {
        $storage = FileKit::storage($this->root);
        $uploads = FileKit::uploads($storage, new FakeFileRepository());
        $valid = str_repeat('a', 4095) . '中';
        $stream = FileKit::stream($valid);
        $record = $uploads->upload($stream, null, 'note.txt', FileVisibility::Private, null, 1);
        fclose($stream);
        self::assertSame('txt', $record->extension);

        $invalid = str_repeat('a', 4096) . "\x00" . 'payload';
        $stream = FileKit::stream($invalid);
        try {
            $uploads->upload($stream, null, 'note.txt', FileVisibility::Private, null, 1);
            self::fail('尾部隐藏二进制应拒绝');
        } catch (FileException $error) {
            self::assertSame('FILE_TYPE_NOT_ALLOWED', $error->errorCode);
        } finally {
            fclose($stream);
        }
    }

    public function testS3AdapterSignsOrganizationPrefixedPathAndPresignedUrl(): void
    {
        $transport = new FakeS3Transport();
        $storage = new S3ObjectStorage(
            new S3StorageConfig(
                endpoint: 'https://objects.example.com',
                bucket: 'sand-files',
                region: 'cn-test-1',
                accessKey: 'access',
                secretKey: str_repeat('k', 16),
                orgId: 1,
                pathPrefix: 'platform',
            ),
            $transport,
        );
        $content = 's3-content';
        $stream = FileKit::stream($content);
        $key = $storage->write($stream);
        fclose($stream);

        self::assertMatchesRegularExpression('/\Aorg\/1\/[a-f0-9]{32}\z/', $key);
        $put = $transport->requests[1] ?? null;
        self::assertIsArray($put);
        self::assertSame('PUT', $put['method']);
        self::assertSame('https://objects.example.com/sand-files/platform/' . $key, $put['url']);
        self::assertSame(strlen($content), $put['size']);
        self::assertStringStartsWith('AWS4-HMAC-SHA256 ', (string) ($put['headers']['authorization'] ?? ''));
        self::assertSame(hash('sha256', $content), $put['headers']['x-amz-content-sha256'] ?? null);

        $url = $storage->temporaryUrl($key, new \DateTimeImmutable('+60 seconds'));
        self::assertStringContainsString('X-Amz-Signature=', $url);
        self::assertStringContainsString('/sand-files/platform/' . $key, $url);
        try {
            $storage->read('org/2/' . str_repeat('a', 32));
            self::fail('跨组织 S3 键应拒绝');
        } catch (FileException $error) {
            self::assertSame(403, $error->status);
        }
    }
}
