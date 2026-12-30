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
        self::assertStringContainsString('--assembly-signing-command', $content);
        self::assertStringContainsString('PLUGIN_SET_MODE="host_baseline"', $content);
        self::assertStringContainsString('--assembly-managed-plugins', $content);
        self::assertStringContainsString('--assembly-managed-plugins-from-ledger', $content);
        self::assertStringContainsString('--assembly-plugin-package', $content);
        self::assertStringContainsString('release-plugin-unpack.php', $content);
        self::assertStringContainsString('ASSEMBLY_EFFECTIVE_PLUGINS="$ASSEMBLY_MANAGED_PLUGINS"', $content);
        self::assertStringContainsString('ASSEMBLY_EFFECTIVE_PLUGINS="$ASSEMBLY_PACKAGE_PLUGINS"', $content);
        self::assertStringContainsString('installedPluginsForServer((string) getenv("SAND_BUILD_EXPORT_SERVER"))', $content);
        self::assertStringContainsString('--managed-plugins "$ASSEMBLY_EFFECTIVE_PLUGINS" --refresh-host-artifacts', $content);
        self::assertStringContainsString('--plugin-set-mode "$PLUGIN_SET_MODE"', $content);
        self::assertStringContainsString('SAND_RELEASE_MANAGED_PLUGINS', $content);
        self::assertStringContainsString('rm -rf "$ASSEMBLY/.publish"', $content);
        self::assertStringContainsString("-name '.publish'", $content);
        self::assertStringContainsString("--exclude='*/.publish'", $content);
        self::assertStringContainsString('if [ -z "$SIGNING_KEY" ] && [ -z "$SIGNING_COMMAND" ]; then', $content);

        $devOnly = file_get_contents($root . '/tools/dev-only-paths.txt');
        self::assertIsString($devOnly);
        self::assertStringContainsString('rm tools/release-plugin-unpack.php', $devOnly);
    }

    public function testReleaseScriptRefusesArtifactWithoutAssemblySigningInterface(): void
    {
        $script = dirname(__DIR__, 6) . '/tools/build-release.sh';
        exec('bash ' . escapeshellarg($script) . ' no-key 2>&1', $output, $code);
        self::assertSame(2, $code, implode("\n", $output));
        self::assertStringContainsString('--assembly-signing-key-file', implode("\n", $output));
    }

    public function testReleaseScriptRejectsConflictingManagedPluginSelectors(): void
    {
        $script = dirname(__DIR__, 6) . '/tools/build-release.sh';
        exec(
            'bash ' . escapeshellarg($script)
                . ' managed-conflict --assembly-managed-plugins sand-hello --assembly-managed-plugins-from-ledger 2>&1',
            $output,
            $code,
        );
        self::assertSame(2, $code, implode("\n", $output));
        self::assertStringContainsString('只能二选一', implode("\n", $output));
    }

    public function testReleaseScriptPreservesHostEntryFilesAcrossComposerInstall(): void
    {
        $content = file_get_contents(dirname(__DIR__, 6) . '/tools/build-release.sh');
        self::assertIsString($content);
        // webman 与 start.php 都是仓内入口，composer 骨架会覆盖；两者都必须先备份、install 后恢复。
        self::assertStringContainsString('cp -p "$SRC/server/webman" "$WORK/sand-webman"', $content);
        self::assertStringContainsString('cp -p "$SRC/server/start.php" "$WORK/sand-start.php"', $content);
        self::assertStringContainsString('cp -p "$WORK/sand-start.php" "$SRC/server/start.php"', $content);
        $backupPosition = strpos($content, '"$WORK/sand-start.php"');
        $installPosition = strpos($content, 'cd "$SRC/server" && composer install');
        $restorePosition = strpos($content, 'cp -p "$WORK/sand-start.php" "$SRC/server/start.php"');
        self::assertNotFalse($backupPosition);
        self::assertNotFalse($installPosition);
        self::assertNotFalse($restorePosition);
        self::assertLessThan($installPosition, $backupPosition, '备份必须在 composer install 之前');
        self::assertLessThan($restorePosition, $installPosition, '恢复必须在 composer install 之后');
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

    public function testContractBuildUsesExternalSigningCommandWithoutReadingPrivateKey(): void
    {
        $root = dirname(__DIR__, 6);
        $pair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($pair);
        $public = sodium_crypto_sign_publickey($pair);
        $kid = 'external-unit-v1';
        $trustFile = $this->dir . '/external-trust.json';
        $trustJson = json_encode([
            'version' => 1,
            'keys' => [[
                'kid' => $kid,
                'alg' => 'Ed25519',
                'public_key' => base64_encode($public),
            ]],
            'revoked_kids' => [],
        ], JSON_UNESCAPED_SLASHES);
        self::assertIsString($trustJson);
        file_put_contents($trustFile, $trustJson);

        $signer = $this->dir . '/assembly-signer.php';
        $encodedSecret = base64_encode($secret);
        file_put_contents(
            $signer,
            <<<PHP
#!/usr/bin/env php
<?php

declare(strict_types=1);

\$payload = file_get_contents(\$argv[1]);
if (!is_string(\$payload)) {
    exit(2);
}
\$secret = base64_decode('{$encodedSecret}', true);
if (!is_string(\$secret)) {
    exit(2);
}
\$signature = sodium_crypto_sign_detached(\$payload, \$secret);
echo json_encode([
    'alg' => 'Ed25519',
    'kid' => \$argv[2],
    'sig' => base64_encode(\$signature),
], JSON_UNESCAPED_SLASHES);

PHP,
        );
        chmod($signer, 0o700);

        $assembly = $this->dir . '/assembly-external';
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/contract-build')
            . ' --assembly ' . escapeshellarg($assembly)
            . ' --release-id rel_external_sign'
            . ' --build-kind compiled'
            . ' --signing-command ' . escapeshellarg($signer)
            . ' --signing-key-id ' . escapeshellarg($kid)
            . ' --trust-root ' . escapeshellarg($trustFile)
            . ' 2>&1';
        exec($command, $output, $code);
        self::assertSame(0, $code, implode("\n", $output));

        $manifestFile = $assembly . '/candidates/rel_external_sign/assembly-manifest.json';
        self::assertFileExists($manifestFile);
        $manifest = json_decode((string) file_get_contents($manifestFile), true);
        self::assertIsArray($manifest);
        self::assertSame('instance', $manifest['plugin_set_mode'] ?? null);
        $signature = $manifest['signature'] ?? null;
        self::assertIsArray($signature);
        self::assertSame($kid, $signature['kid'] ?? null);
        self::assertSame('Ed25519', $signature['alg'] ?? null);
    }

    public function testContractBuildRejectsMalformedExternalSignatureEnvelope(): void
    {
        $root = dirname(__DIR__, 6);
        $signer = $this->dir . '/bad-assembly-signer.php';
        file_put_contents(
            $signer,
            <<<'PHP'
#!/usr/bin/env php
<?php

declare(strict_types=1);

echo json_encode([
    'alg' => 'Ed25519',
    'kid' => $argv[2],
    'sig' => str_repeat('AA', 64),
    'extra' => true,
]);

PHP,
        );
        chmod($signer, 0o700);
        $trustFile = $this->dir . '/bad-external-trust.json';
        file_put_contents($trustFile, json_encode([
            'version' => 1,
            'keys' => [[
                'kid' => 'bad-envelope-unit',
                'alg' => 'Ed25519',
                'public_key' => base64_encode(str_repeat("\x01", SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES)),
            ]],
            'revoked_kids' => [],
        ], JSON_UNESCAPED_SLASHES));

        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/contract-build')
            . ' --assembly ' . escapeshellarg($this->dir . '/assembly-bad-external')
            . ' --release-id rel_bad_external_sign'
            . ' --build-kind compiled'
            . ' --signing-command ' . escapeshellarg($signer)
            . ' --signing-key-id bad-envelope-unit'
            . ' --trust-root ' . escapeshellarg($trustFile)
            . ' 2>&1';
        exec($command, $output, $code);
        self::assertSame(1, $code, implode("\n", $output));
        self::assertStringContainsString('装配外部签名信封字段必须严格为 alg/kid/sig', implode("\n", $output));
    }

    public function testContractBuildRejectsInvalidExternalSignatureBytes(): void
    {
        $root = dirname(__DIR__, 6);
        $pair = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($pair);
        $kid = 'bad-signature-unit';
        $trustFile = $this->dir . '/bad-signature-trust.json';
        file_put_contents($trustFile, json_encode([
            'version' => 1,
            'keys' => [[
                'kid' => $kid,
                'alg' => 'Ed25519',
                'public_key' => base64_encode($public),
            ]],
            'revoked_kids' => [],
        ], JSON_UNESCAPED_SLASHES));
        $signer = $this->dir . '/wrong-signature-signer.php';
        file_put_contents(
            $signer,
            <<<'PHP'
#!/usr/bin/env php
<?php

declare(strict_types=1);

echo json_encode([
    'alg' => 'Ed25519',
    'kid' => $argv[2],
    'sig' => base64_encode(str_repeat("\0", SODIUM_CRYPTO_SIGN_BYTES)),
]);

PHP,
        );
        chmod($signer, 0o700);

        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/contract-build')
            . ' --assembly ' . escapeshellarg($this->dir . '/assembly-wrong-signature')
            . ' --release-id rel_wrong_signature'
            . ' --build-kind compiled'
            . ' --signing-command ' . escapeshellarg($signer)
            . ' --signing-key-id ' . escapeshellarg($kid)
            . ' --trust-root ' . escapeshellarg($trustFile)
            . ' 2>&1';
        exec($command, $output, $code);
        self::assertSame(1, $code, implode("\n", $output));
        self::assertStringContainsString('签名校验失败', implode("\n", $output));
    }

    public function testContractBuildRejectsDirectKeyAndExternalSignerTogether(): void
    {
        $root = dirname(__DIR__, 6);
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/contract-build')
            . ' --assembly ' . escapeshellarg($this->dir . '/assembly-conflict')
            . ' --signing-key-file ' . escapeshellarg($this->dir . '/key')
            . ' --signing-command ' . escapeshellarg($this->dir . '/signer')
            . ' --signing-key-id conflict-unit 2>&1';
        exec($command, $output, $code);
        self::assertSame(2, $code, implode("\n", $output));
        self::assertStringContainsString('只能二选一', implode("\n", $output));
    }

    public function testUpgradeAssemblyScriptIsPresentAndSyntaxValid(): void
    {
        $script = dirname(__DIR__, 6) . '/tools/upgrade-assembly.sh';
        self::assertFileExists($script);
        exec('bash -n ' . escapeshellarg($script) . ' 2>&1', $output, $code);
        self::assertSame(0, $code, implode("\n", $output));
        $content = file_get_contents($script);
        self::assertIsString($content);
        self::assertStringContainsString('--managed-plugins-from-ledger', $content);
        self::assertStringContainsString('--plugin-set-mode instance', $content);
        self::assertStringContainsString('--signing-command', $content);
        self::assertStringContainsString('先持发布租约再改共享产物', $content);
        self::assertStringContainsString('绝不把旧快照覆盖到另一发布者刚激活的新代次上', $content);
        self::assertStringContainsString('--refresh-host-artifacts', $content);
        self::assertStringContainsString('--max-connections', $content);
        self::assertStringContainsString('--worker-processes', $content);
        self::assertSame(1, substr_count($content, 'php "$ROOT/tools/contract-build"'));
        exec(escapeshellarg($script) . ' --help 2>&1', $helpOutput, $helpCode);
        self::assertSame(0, $helpCode, implode("\n", $helpOutput));
        self::assertStringContainsString('tools/upgrade-assembly.sh --signing-command', implode("\n", $helpOutput));
        self::assertStringNotContainsString('set -euo pipefail', implode("\n", $helpOutput));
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
