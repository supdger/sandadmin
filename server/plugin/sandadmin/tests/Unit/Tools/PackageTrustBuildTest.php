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

    public function testReleaseScriptRefusesArtifactWithoutAssemblySigningKey(): void
    {
        $script = dirname(__DIR__, 6) . '/tools/build-release.sh';
        exec('bash ' . escapeshellarg($script) . ' no-key 2>&1', $output, $code);
        self::assertSame(2, $code, implode("\n", $output));
        self::assertStringContainsString('--assembly-signing-key-file', implode("\n", $output));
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

    public function testContractBuildRejectsMissingExpectedPreviousValue(): void
    {
        $root = dirname(__DIR__, 6);
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/contract-build')
            . ' --assembly ' . escapeshellarg($this->dir . '/assembly')
            . ' --expected-previous 2>&1';
        exec($command, $output, $code);
        self::assertSame(2, $code, implode("\n", $output));
        self::assertStringContainsString('--expected-previous 缺少代次标识', implode("\n", $output));
    }

    public function testContractBuildAcceptsRawSigningKeyWithBoundaryWhitespaceBytes(): void
    {
        $root = dirname(__DIR__, 6);
        $seed = "\n" . str_repeat('s', 30) . "\n";
        self::assertSame(SODIUM_CRYPTO_SIGN_SEEDBYTES, strlen($seed));
        $pair = sodium_crypto_sign_seed_keypair($seed);
        $secret = sodium_crypto_sign_secretkey($pair);
        $public = sodium_crypto_sign_publickey($pair);
        $keyFile = $this->dir . '/raw-signing.key';
        file_put_contents($keyFile, $seed);
        $trustFile = $this->dir . '/assembly-trust.json';
        $trustJson = json_encode([
            'version' => 1,
            'keys' => [[
                'kid' => 'raw-boundary-unit',
                'alg' => 'Ed25519',
                'public_key' => base64_encode($public),
            ]],
            'revoked_kids' => [],
        ], JSON_UNESCAPED_SLASHES);
        self::assertIsString($trustJson);
        file_put_contents($trustFile, $trustJson);
        self::assertSame(SODIUM_CRYPTO_SIGN_SECRETKEYBYTES, strlen($secret));

        $assembly = $this->dir . '/assembly';
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/contract-build')
            . ' --assembly ' . escapeshellarg($assembly)
            . ' --release-id rel_raw_key'
            . ' --signing-key-file ' . escapeshellarg($keyFile)
            . ' --signing-key-id raw-boundary-unit'
            . ' --trust-root ' . escapeshellarg($trustFile)
            . ' 2>&1';
        exec($command, $output, $code);
        self::assertSame(0, $code, implode("\n", $output));
        self::assertFileExists($assembly . '/candidates/rel_raw_key/assembly-manifest.json');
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
