<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Package\PackageTrustKey;
use Sandadmin\Tests\Support\FileKit;

/** 发布注入机制的静态与命令级证据：不跑发布构建、不产出生产包。
 * behavior-test-gate: static-rule
 */
final class PackageTrustBuildTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = FileKit::scratchRoot();
        mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            FileKit::removeTree($this->dir);
            $this->dir = '';
        }
    }

    public function testReleaseScriptHasControlledTrustRootInjection(): void
    {
        $root = dirname(__DIR__, 6);
        $script = $root . '/tools/build-release.sh';
        exec('bash -n ' . escapeshellarg($script) . ' 2>&1', $output, $code);
        self::assertSame(0, $code, implode("\n", $output));
        $content = file_get_contents($script);
        self::assertIsString($content);
        self::assertStringContainsString('--package-trust-root', $content);
        self::assertStringContainsString('package-trust-root-check.php', $content);
        self::assertStringContainsString('$SRC/server/plugin/sandadmin/config/package-trust-root.json', $content);
    }

    public function testReleaseSelfCheckMetadataCannotOverwritePublishedFiles(): void
    {
        $root = dirname(__DIR__, 6);
        $content = file_get_contents($root . '/tools/build-release.sh');
        self::assertIsString($content);
        self::assertStringContainsString('SELF_CHECK_DIR="$DIST/self-check"', $content);
        self::assertStringContainsString('--dist "$SELF_CHECK_DIR"', $content);
        self::assertStringNotContainsString('--version "$VERSION-self-check"', $content);
        self::assertStringNotContainsString('cp "$RELEASE_MANIFEST" "$DIST/$PKG.release-manifest.json"', $content);
    }

    public function testTrustRootCheckerAcceptsOfficialAndRejectsTestKey(): void
    {
        $root = dirname(__DIR__, 6);
        $checker = $root . '/tools/package-trust-root-check.php';
        $official = $this->writeRoot('official-release-check');
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($checker) . ' ' . escapeshellarg($official) . ' --require-official 2>&1', $output, $code);
        self::assertSame(0, $code, implode("\n", $output));

        $testKey = $this->writeRoot('official-test-release-check');
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($checker) . ' ' . escapeshellarg($testKey) . ' --require-official 2>&1', $again, $testCode);
        self::assertSame(1, $testCode, implode("\n", $again));

        $revokedOnly = $this->writeRoot('official-revoked-only', ['official-revoked-only']);
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($checker) . ' ' . escapeshellarg($revokedOnly) . ' --require-official 2>&1', $third, $revokedCode);
        self::assertSame(1, $revokedCode, implode("\n", $third));
    }

    /** @param list<string> $revokedKids */
    private function writeRoot(string $kid, array $revokedKids = []): string
    {
        $pair = sodium_crypto_sign_keypair();
        $publicKey = sodium_crypto_sign_publickey($pair);
        $document = [
            'version' => 1,
            'keys' => [[
                'kid' => $kid,
                'alg' => 'Ed25519',
                'public_key' => base64_encode($publicKey),
                'fingerprint' => PackageTrustKey::fingerprintFor($publicKey),
            ]],
            'revoked_kids' => $revokedKids,
        ];
        $encoded = json_encode($document, JSON_UNESCAPED_SLASHES);
        self::assertIsString($encoded);
        $file = $this->dir . '/' . $kid . '.json';
        file_put_contents($file, $encoded);

        return $file;
    }
}
