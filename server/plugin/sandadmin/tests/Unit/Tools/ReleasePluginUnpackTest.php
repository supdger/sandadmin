<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Package\PackageTrustKey;
use Sandadmin\Tests\Support\FileKit;

/** 正式发行受管插件 zip 注入：验签先于解包，zip 与签名侧车不进发布树。 */
final class ReleasePluginUnpackTest extends TestCase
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

    public function testSignedManagedPluginZipIsUnpackedIntoReleaseTree(): void
    {
        [$src, $zip] = $this->fixture(true);
        [$code, $output] = $this->runUnpacker($src, $zip);

        self::assertSame(0, $code, implode("\n", $output));
        self::assertSame('sand-hello', implode('', $output));
        self::assertFileExists($src . '/server/plugin/sand-hello/manifest.json');
        self::assertFileExists($src . '/server/plugin/sand-hello/contract/openapi.yaml');
        self::assertFileExists($src . '/server/plugin/sand-hello/plugin-web/sand-hello/index.tsx');
        self::assertDirectoryDoesNotExist($src . '/admin-web/src/plugins/sand-hello');
        self::assertFileDoesNotExist($src . '/server/plugin/sand-hello.zip');
        self::assertFileDoesNotExist($src . '/server/plugin/sand-hello.zip.sig');
    }

    public function testBadSignatureIsRejectedBeforeAnyPayloadWrite(): void
    {
        [$src, $zip] = $this->fixture(false);
        [$code, $output] = $this->runUnpacker($src, $zip);

        self::assertSame(1, $code, implode("\n", $output));
        self::assertStringContainsString('验签失败', implode("\n", $output));
        self::assertDirectoryDoesNotExist($src . '/server/plugin/sand-hello');
        self::assertFileExists($src . '/admin-web/src/plugins/sand-hello/index.tsx');
    }

    /** @return array{string, string} */
    private function fixture(bool $validSignature): array
    {
        $root = dirname(__DIR__, 6);
        $src = $this->dir . '/src-' . ($validSignature ? 'valid' : 'bad');
        mkdir($src . '/server/plugin/sandadmin/config', 0755, true);
        mkdir($src . '/server/vendor', 0755, true);
        file_put_contents($src . '/server/build-manifest.json', '{"build_kind":"compiled"}');
        file_put_contents(
            $src . '/server/vendor/autoload.php',
            '<?php require ' . var_export($root . '/server/vendor/autoload.php', true) . ";\n",
        );
        $pair = sodium_crypto_sign_keypair();
        $publicKey = sodium_crypto_sign_publickey($pair);
        $kid = 'official-release-unit-v1';
        $trust = [
            'version' => 1,
            'keys' => [[
                'kid' => $kid,
                'alg' => 'Ed25519',
                'public_key' => base64_encode($publicKey),
                'fingerprint' => PackageTrustKey::fingerprintFor($publicKey),
            ]],
            'revoked_kids' => [],
        ];
        file_put_contents(
            $src . '/server/plugin/sandadmin/config/package-trust-root.json',
            json_encode($trust, JSON_UNESCAPED_SLASHES),
        );
        mkdir($src . '/admin-web/src/plugins/sand-hello', 0755, true);
        file_put_contents($src . '/admin-web/src/plugins/sand-hello/index.tsx', 'stale host copy');

        $zip = $this->dir . '/sand-hello-' . ($validSignature ? 'valid' : 'bad') . '.zip';
        $fixture = $root . '/server/plugin/sandadmin/tests/Fixtures/plugin/sand-hello';
        $archive = new \ZipArchive();
        self::assertTrue($archive->open($zip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $archive->addFile($fixture . '/manifest.json', 'manifest.json');
        $archive->addFile($fixture . '/contract/openapi.yaml', 'plugin/sand-hello/contract/openapi.yaml');
        $archive->addFile($fixture . '/config/route.php', 'plugin/sand-hello/config/route.php');
        $archive->addFile($fixture . '/config/route.generated.php', 'plugin/sand-hello/config/route.generated.php');
        $archive->addFile(
            $root . '/admin-web/src/plugins/sand-hello/index.tsx',
            'plugin/sand-hello/plugin-web/sand-hello/index.tsx',
        );
        $archive->close();

        $bytes = file_get_contents($zip);
        self::assertIsString($bytes);
        $signature = sodium_crypto_sign_detached($validSignature ? $bytes : $bytes . 'tampered', sodium_crypto_sign_secretkey($pair));
        $envelope = json_encode(['kid' => $kid, 'alg' => 'Ed25519', 'sig' => base64_encode($signature)], JSON_UNESCAPED_SLASHES);
        self::assertIsString($envelope);
        file_put_contents($zip . '.sig', $envelope);

        return [$src, $zip];
    }

    /** @return array{int, list<string>} */
    private function runUnpacker(string $src, string $zip): array
    {
        $root = dirname(__DIR__, 6);
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/release-plugin-unpack.php')
            . ' --src ' . escapeshellarg($src) . ' ' . escapeshellarg($zip) . ' 2>&1';
        $output = [];
        $code = 0;
        exec($command, $output, $code);

        return [$code, $output];
    }
}
