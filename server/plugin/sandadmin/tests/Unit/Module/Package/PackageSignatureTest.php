<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Package\PackageSignature;
use Sandadmin\Module\Package\PackageTrustFile;
use Sandadmin\Module\Package\PackageTrustKey;
use Sandadmin\Module\Package\PackageTrustSet;
use Sandadmin\Module\Package\PackageTrustStore;
use Sandadmin\Tests\Support\FileKit;
use Sandadmin\Tests\Support\PackageKit;
use Sandadmin\Tests\Support\PackageSigningKit;

/**
 * 验签器单测：固定 official-test 钥只用于 development 测试信任根；
 * 轮换与部署方密钥在运行时生成、只落测试临时目录。
 */
final class PackageSignatureTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = FileKit::scratchRoot();
        if (!mkdir($this->dir, 0755, true) && !is_dir($this->dir)) {
            self::fail('无法创建测试临时目录');
        }
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            FileKit::removeTree($this->dir);
            $this->dir = '';
        }
    }

    public function testEmbeddedTestKeyVerifiesInDevelopment(): void
    {
        [$file, $signatureFile] = $this->signedContent(PackageSigningKit::TEST_KID);
        $store = $this->repoStore('development');

        $result = PackageSignature::checkPackage($file, $signatureFile, $store->load(), false);

        self::assertTrue($result['verified'], implode("\n", $result['problems']));
        self::assertSame([], $result['problems']);
    }

    public function testCompiledBuildDoesNotTrustTestKey(): void
    {
        [$file, $signatureFile] = $this->signedContent(PackageSigningKit::TEST_KID);
        $store = $this->repoStore('compiled');

        $result = PackageSignature::checkPackage($file, $signatureFile, $store->load(), false);

        self::assertFalse($result['verified']);
        self::assertNotEmpty($result['problems']);
    }

    public function testSidecarWithoutKidIsRejected(): void
    {
        [$file] = $this->signedContent(PackageSigningKit::TEST_KID);
        $signatureFile = $this->dir . '/no-kid.sig';
        file_put_contents($signatureFile, '{"alg":"Ed25519","sig":"' . str_repeat('a', 88) . '"}');

        $result = PackageSignature::checkPackage($file, $signatureFile, PackageTrustSet::empty(), true);

        self::assertFalse($result['verified']);
        self::assertNotEmpty($result['problems']);
    }

    public function testUnknownKidIsRejected(): void
    {
        [$file, $signatureFile] = $this->signedContent('official-test-unknown');
        $store = $this->repoStore('development');

        $result = PackageSignature::checkPackage($file, $signatureFile, $store->load(), false);

        self::assertFalse($result['verified']);
        self::assertNotEmpty($result['problems']);
    }

    public function testRevokedKidIsRejectedEvenWhenKeyRemains(): void
    {
        [$file, $signatureFile] = $this->signedContent(PackageSigningKit::TEST_KID);
        $trusted = $this->trustSet(
            [PackageSigningKit::TEST_KID => PackageSigningKit::testPublicKey()],
            PackageTrustKey::SOURCE_TEST,
            [PackageSigningKit::TEST_KID],
        );

        $result = PackageSignature::checkPackage($file, $signatureFile, $trusted, false);

        self::assertFalse($result['verified']);
        self::assertNotEmpty($result['problems']);
    }

    public function testRotationWindowAcceptsLiveKeysAndRejectsRevokedOne(): void
    {
        [$file] = $this->signedContent(PackageSigningKit::TEST_KID);
        $bytes = file_get_contents($file);
        self::assertIsString($bytes);
        $first = sodium_crypto_sign_keypair();
        $second = sodium_crypto_sign_keypair();
        $firstKid = 'official-rotation-a';
        $secondKid = 'official-rotation-b';
        $keys = [
            $firstKid => sodium_crypto_sign_publickey($first),
            $secondKid => sodium_crypto_sign_publickey($second),
        ];
        $trusted = $this->trustSet($keys, PackageTrustKey::SOURCE_OFFICIAL);
        $firstSignature = $this->dir . '/rotation-a.sig';
        $secondSignature = $this->dir . '/rotation-b.sig';
        PackageSigningKit::writeSidecar($firstSignature, $firstKid, sodium_crypto_sign_detached($bytes, sodium_crypto_sign_secretkey($first)));
        PackageSigningKit::writeSidecar($secondSignature, $secondKid, sodium_crypto_sign_detached($bytes, sodium_crypto_sign_secretkey($second)));

        self::assertTrue(PackageSignature::checkPackage($file, $firstSignature, $trusted, false)['verified']);
        self::assertTrue(PackageSignature::checkPackage($file, $secondSignature, $trusted, false)['verified']);

        $revoked = $this->trustSet($keys, PackageTrustKey::SOURCE_OFFICIAL, [$firstKid]);
        self::assertFalse(PackageSignature::checkPackage($file, $firstSignature, $revoked, false)['verified']);
        self::assertTrue(PackageSignature::checkPackage($file, $secondSignature, $revoked, false)['verified']);
    }

    public function testDeploymentKeyNeedsWhitelist(): void
    {
        [$file] = $this->signedContent(PackageSigningKit::TEST_KID);
        $bytes = file_get_contents($file);
        self::assertIsString($bytes);
        $pair = sodium_crypto_sign_keypair();
        $kid = 'deploy-local-key';
        $signatureFile = $this->dir . '/deploy.sig';
        PackageSigningKit::writeSidecar($signatureFile, $kid, sodium_crypto_sign_detached($bytes, sodium_crypto_sign_secretkey($pair)));

        $unsignedTrust = PackageTrustSet::empty();
        self::assertFalse(PackageSignature::checkPackage($file, $signatureFile, $unsignedTrust, false)['verified']);

        $whitelist = $this->trustSet([$kid => sodium_crypto_sign_publickey($pair)], PackageTrustKey::SOURCE_WHITELIST);
        $result = PackageSignature::checkPackage($file, $signatureFile, $whitelist, false);
        self::assertTrue($result['verified'], implode("\n", $result['problems']));
    }

    public function testMalformedOrLegacySignatureCannotUseAllowUnsigned(): void
    {
        [$file, , $rawSignature] = $this->signedContent(PackageSigningKit::TEST_KID);
        $legacy = $this->dir . '/legacy.sig';
        file_put_contents($legacy, base64_encode($rawSignature));

        $result = PackageSignature::checkPackage($file, $legacy, PackageTrustSet::empty(), true);

        self::assertFalse($result['verified']);
        self::assertNotEmpty($result['problems']);
    }

    public function testMissingSignatureOnlyThenAllowUnsignedPasses(): void
    {
        [$file] = $this->signedContent(PackageSigningKit::TEST_KID);

        $denied = PackageSignature::checkPackage($file, null, PackageTrustSet::empty(), false);
        self::assertFalse($denied['verified']);
        self::assertNotEmpty($denied['problems']);

        $allowed = PackageSignature::checkPackage($file, null, PackageTrustSet::empty(), true);
        self::assertFalse($allowed['verified']);
        self::assertSame([], $allowed['problems']);
    }

    public function testTamperedPackageIsRejected(): void
    {
        [$file, $signatureFile] = $this->signedContent(PackageSigningKit::TEST_KID);
        file_put_contents($file, 'tampered-bytes');
        $store = $this->repoStore('development');

        $result = PackageSignature::checkPackage($file, $signatureFile, $store->load(), false);

        self::assertFalse($result['verified']);
        self::assertNotEmpty($result['problems']);
    }

    public function testRepositoryTrustRootHasNoProductionKeyAndTestKeyIsMarked(): void
    {
        $root = PackageKit::repoRoot();
        $production = json_decode((string) file_get_contents($root . '/server/plugin/sandadmin/config/package-trust-root.json'), true);
        self::assertIsArray($production);
        self::assertSame([], $production['keys']);
        $test = json_decode((string) file_get_contents($root . '/server/plugin/sandadmin/config/package-trust-test-keys.json'), true);
        self::assertIsArray($test);
        $keys = $test['keys'] ?? null;
        self::assertIsArray($keys);
        self::assertNotSame([], $keys);
        foreach ($keys as $entry) {
            self::assertIsArray($entry);
            $kid = $entry['kid'] ?? null;
            self::assertIsString($kid);
            self::assertStringStartsWith('official-test-', $kid);
        }
    }

    /**
     * @param array<string, string> $keys kid => 32 字节原始公钥
     * @param list<string> $revokedKids
     */
    private function trustSet(array $keys, string $source, array $revokedKids = []): PackageTrustSet
    {
        $entries = [];
        foreach ($keys as $kid => $publicKey) {
            $entries[] = [
                'kid' => $kid,
                'alg' => 'Ed25519',
                'public_key' => base64_encode($publicKey),
                'fingerprint' => PackageTrustKey::fingerprintFor($publicKey),
            ];
        }
        $encoded = json_encode(['version' => 1, 'keys' => $entries, 'revoked_kids' => $revokedKids], JSON_UNESCAPED_SLASHES);
        self::assertIsString($encoded);
        $parsed = PackageTrustFile::parse($encoded, $source);
        self::assertSame([], $parsed['problems']);

        return new PackageTrustSet($parsed['keys'], $parsed['revoked_kids'], $parsed['problems']);
    }

    private function repoStore(string $buildKind): PackageTrustStore
    {
        $manifest = $this->dir . '/build-manifest-' . $buildKind . '.json';
        file_put_contents($manifest, '{"build_kind":"' . $buildKind . '"}');
        $root = PackageKit::repoRoot();

        return new PackageTrustStore(
            $root . '/server/plugin/sandadmin/config/package-trust-root.json',
            $root . '/server/plugin/sandadmin/config/package-trust-test-keys.json',
            $this->dir . '/missing-whitelist.json',
            $manifest,
        );
    }

    /**
     * 造一份内容并用内嵌 development-only 测试私钥签名。
     *
     * @return array{0: string, 1: string, 2: string} zip、侧车、原始签名
     */
    private function signedContent(string $kid): array
    {
        $file = $this->dir . '/payload-' . bin2hex(random_bytes(4)) . '.zip';
        file_put_contents($file, 'zip-bytes-' . bin2hex(random_bytes(8)));
        $bytes = file_get_contents($file);
        self::assertIsString($bytes);
        $signature = PackageSigningKit::signWithTestKey($bytes);
        $signatureFile = $this->dir . '/pkg-' . bin2hex(random_bytes(4)) . '.sig';
        PackageSigningKit::writeSidecar($signatureFile, $kid, $signature);

        return [$file, $signatureFile, $signature];
    }

    public function testCheckPackageWithDigestReturnsKidAndRejectsBadDigestBeforeSignature(): void
    {
        [$file, $signatureFile] = $this->signedContent(PackageSigningKit::TEST_KID);
        $digest = hash_file('sha256', $file);
        self::assertIsString($digest);
        $store = $this->repoStore('development');

        self::assertTrue($store->hasUsableKeys());
        self::assertFalse($this->repoStore('compiled')->hasUsableKeys());

        $ok = PackageSignature::checkPackageWithDigest($file, $digest, $signatureFile, $store->load(), false);
        self::assertTrue($ok['verified']);
        self::assertSame($digest, $ok['sha256']);
        self::assertSame(PackageSigningKit::TEST_KID, $ok['kid']);
        self::assertSame(PackageTrustKey::SOURCE_TEST, $ok['source']);
        self::assertNull($ok['error_code']);

        $badDigest = PackageSignature::checkPackageWithDigest($file, str_repeat('0', 64), $signatureFile, $store->load(), false);
        self::assertFalse($badDigest['verified']);
        self::assertSame(\Sandadmin\Contract\Generated\ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID, $badDigest['error_code']);
    }
}
