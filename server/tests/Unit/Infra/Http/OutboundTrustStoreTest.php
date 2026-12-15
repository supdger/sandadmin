<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Http;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Http\OutboundTrustStore;
use Sandadmin\Tests\Support\FileKit;

/** 内部 CA 追加信任：系统根与内部根合成私有 bundle，缺文件或坏证书 fail-closed。 */
final class OutboundTrustStoreTest extends TestCase
{
    /** @var list<string> */
    private array $roots = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            FileKit::removeTree($root);
        }
        $this->roots = [];
    }

    public function testInternalCaAppendedToSystemBundle(): void
    {
        $root = $this->scratch();
        $system = $root . '/system.pem';
        $internal = $root . '/internal.pem';
        file_put_contents($system, self::certificate('system-root'));
        file_put_contents($internal, self::certificate('internal-root'));

        $store = new OutboundTrustStore([
            'system_ca_bundle_path' => $system,
            'internal_ca_paths' => [$internal],
        ]);
        $path = $store->path();

        self::assertIsString($path);
        self::assertFileExists($path);
        $content = file_get_contents($path);
        self::assertIsString($content);
        self::assertSame(2, substr_count($content, 'BEGIN CERTIFICATE'));
        self::assertSame(0600, fileperms($path) & 0777);
        $store->close();
        self::assertFileDoesNotExist($path);
    }

    public function testNoInternalCaUsesSystemDefault(): void
    {
        $store = new OutboundTrustStore([]);

        self::assertNull($store->path());
    }

    public function testExplicitSystemCaUsedWithoutInternalCaAndNotDeleted(): void
    {
        $root = $this->scratch();
        $system = $root . '/system.pem';
        file_put_contents($system, self::certificate('system-root'));

        $store = new OutboundTrustStore(['system_ca_bundle_path' => $system]);
        self::assertSame($system, $store->path());
        $store->close();

        self::assertFileExists($system);
    }

    public function testSystemCaFileUrlUsesNativePathForCurl(): void
    {
        $root = $this->scratch();
        $system = $root . '/system.pem';
        file_put_contents($system, self::certificate('system-root'));

        foreach (['file://' . $system, 'file://localhost' . $system] as $location) {
            $store = new OutboundTrustStore(['system_ca_bundle_path' => $location]);
            self::assertSame($system, $store->path());
            $store->close();
        }
    }

    public function testUnsupportedSystemCaFileUrlRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('系统 CA bundle file URL 只支持本机绝对路径');
        new OutboundTrustStore(['system_ca_bundle_path' => 'file://example.com/etc/ssl/cert.pem']);
    }

    public function testMissingExplicitSystemCaRejectedWithoutInternalCa(): void
    {
        $root = $this->scratch();

        $this->expectException(InvalidArgumentException::class);
        new OutboundTrustStore(['system_ca_bundle_path' => $root . '/missing.pem']);
    }

    public function testMissingInternalCaRejected(): void
    {
        $root = $this->scratch();
        $system = $root . '/system.pem';
        file_put_contents($system, self::certificate('system-root'));

        $this->expectException(InvalidArgumentException::class);
        new OutboundTrustStore([
            'system_ca_bundle_path' => $system,
            'internal_ca_paths' => [$root . '/missing.pem'],
        ]);
    }

    public function testInvalidCertificateRejected(): void
    {
        $root = $this->scratch();
        $system = $root . '/system.pem';
        $internal = $root . '/internal.pem';
        file_put_contents($system, self::certificate('system-root'));
        file_put_contents($internal, "-----BEGIN CERTIFICATE-----\nbad\n-----END CERTIFICATE-----\n");

        $this->expectException(InvalidArgumentException::class);
        new OutboundTrustStore([
            'system_ca_bundle_path' => $system,
            'internal_ca_paths' => [$internal],
        ]);
    }

    private function scratch(): string
    {
        $root = FileKit::scratchRoot();
        $this->roots[] = $root;
        mkdir($root, 0777, true);

        return $root;
    }

    private static function certificate(string $name): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
        $signingKey = $key;
        $csr = openssl_csr_new(['commonName' => $name], $signingKey);
        self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
        self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $signingKey);
        $certificate = openssl_csr_sign($csr, null, $signingKey, 1);
        self::assertInstanceOf(\OpenSSLCertificate::class, $certificate);
        $pem = '';
        self::assertTrue(openssl_x509_export($certificate, $pem));
        self::assertIsString($pem);

        return $pem;
    }
}
