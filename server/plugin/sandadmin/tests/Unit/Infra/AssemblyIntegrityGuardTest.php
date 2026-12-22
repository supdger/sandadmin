<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\AssemblyIntegrityGuard;
use Sandadmin\Infra\KernelLocationException;
use Sandadmin\Infra\KernelPathOptions;
use Sandadmin\Infra\KernelPaths;

/**
 * 装配代次完整性、签名、路由登记与符号链接边界的负向阻断单测。
 */
final class AssemblyIntegrityGuardTest extends TestCase
{
    /** @var list<string> */
    private array $scratchDirs = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->scratchDirs) as $dir) {
            $this->removeTree($dir);
        }
        $this->scratchDirs = [];
    }

    public function testValidSignedAssemblyPassesAndReturnsActivePath(): void
    {
        $fixture = $this->createValidAssemblyFixture();

        self::assertSame($fixture['active'], AssemblyIntegrityGuard::validatedActiveAssembly($fixture['paths']));
    }

    public function testAssemblyDefaultsClosedEvenWhenPointerExists(): void
    {
        $fixture = $this->createValidAssemblyFixture();
        $paths = KernelPaths::fromHostRoot(
            $fixture['host'],
            options: new KernelPathOptions(assemblyEnabled: false, readEnvironment: false),
        );

        self::assertNull($paths->activeAssembly());
        self::assertNull(AssemblyIntegrityGuard::validatedActiveAssembly($paths));
    }

    public function testEnabledAssemblyWithoutPointerFailsClosed(): void
    {
        $fixture = $this->createValidAssemblyFixture();
        unlink($fixture['host'] . '/config/plugin/sandadmin/assembly/current.json');

        $this->expectException(KernelLocationException::class);
        $this->expectExceptionMessage('缺少激活指针');
        AssemblyIntegrityGuard::validatedActiveAssembly($fixture['paths']);
    }

    public function testMissingPluginRouteManifestFailsClosed(): void
    {
        $fixture = $this->createValidAssemblyFixture();
        unlink($fixture['active'] . '/plugin-routes.json');

        $this->expectException(KernelLocationException::class);
        AssemblyIntegrityGuard::validatedActiveAssembly($fixture['paths']);
    }

    public function testCorruptedPluginRouteJsonFailsClosed(): void
    {
        $fixture = $this->createValidAssemblyFixture();
        file_put_contents($fixture['active'] . '/plugin-routes.json', '{broken');

        $this->expectException(KernelLocationException::class);
        AssemblyIntegrityGuard::validatedActiveAssembly($fixture['paths']);
    }

    public function testTamperedMemberDigestFailsClosed(): void
    {
        $fixture = $this->createValidAssemblyFixture();
        file_put_contents($fixture['active'] . '/permissions.json', '{"tampered":true}');

        $this->expectException(KernelLocationException::class);
        $this->expectExceptionMessage('摘要');
        AssemblyIntegrityGuard::validatedActiveAssembly($fixture['paths']);
    }

    public function testInvalidGenerationSignatureFailsClosed(): void
    {
        $fixture = $this->createValidAssemblyFixture();
        $manifestFile = $fixture['active'] . '/assembly-manifest.json';
        $manifest = json_decode((string) file_get_contents($manifestFile), true);
        self::assertIsArray($manifest);
        self::assertIsArray($manifest['signature']);
        $manifest['signature']['sig'] = base64_encode(random_bytes(SODIUM_CRYPTO_SIGN_BYTES));
        file_put_contents($manifestFile, json_encode($manifest, JSON_THROW_ON_ERROR));

        $this->expectException(KernelLocationException::class);
        $this->expectExceptionMessage('签名');
        AssemblyIntegrityGuard::validatedActiveAssembly($fixture['paths']);
    }

    public function testUnregisteredOrSymlinkedAssemblyFileFailsClosed(): void
    {
        $fixture = $this->createValidAssemblyFixture();
        $outside = $this->createScratchDir('sand-assembly-outside-');
        $this->writeFile($outside . '/escape.json', '{}');
        if (!symlink($outside . '/escape.json', $fixture['active'] . '/translations/escape.json')) {
            self::fail('无法创建测试软链');
        }

        $this->expectException(KernelLocationException::class);
        $this->expectExceptionMessage('符号链接');
        AssemblyIntegrityGuard::validatedActiveAssembly($fixture['paths']);
    }

    public function testCurrentPointerSymlinkEscapeFailsClosed(): void
    {
        $fixture = $this->createValidAssemblyFixture();
        $outside = $this->createScratchDir('sand-assembly-pointer-outside-');
        $outsidePointer = $outside . '/current.json';
        $this->writeFile($outsidePointer, '{"release_id":"rel-20261222"}');
        $pointer = $fixture['host'] . '/config/plugin/sandadmin/assembly/current.json';
        unlink($pointer);
        if (!symlink($outsidePointer, $pointer)) {
            self::fail('无法创建测试软链');
        }

        $this->expectException(KernelLocationException::class);
        AssemblyIntegrityGuard::validatedActiveAssembly($fixture['paths']);
    }

    public function testReleaseDirectorySymlinkEscapeFailsClosed(): void
    {
        $fixture = $this->createValidAssemblyFixture();
        $outside = $this->createScratchDir('sand-assembly-release-outside-');
        $release = $fixture['active'];
        $this->removeTree($release);
        if (!symlink($outside, $release)) {
            self::fail('无法创建测试软链');
        }

        $this->expectException(KernelLocationException::class);
        AssemblyIntegrityGuard::validatedActiveAssembly($fixture['paths']);
    }

    /** @return array{host: string, paths: KernelPaths, active: string} */
    private function createValidAssemblyFixture(): array
    {
        $hostRoot = $this->createScratchDir('sand-assembly-host-');
        $kernelRoot = $hostRoot . '/plugin/sandadmin';
        $this->mkdir($kernelRoot . '/src');
        $this->mkdir($kernelRoot . '/config');
        $this->mkdir($kernelRoot . '/contract');
        $this->writeFile($kernelRoot . '/composer.json', '{"version":"1.0.0"}');
        $this->writeFile($kernelRoot . '/contract/openapi.yaml', "openapi: 3.1.0\n");
        $this->writeFile($kernelRoot . '/config/route.php', "<?php\n");
        $this->writeFile($hostRoot . '/build-manifest.json', '{"build_kind":"compiled"}');

        $keys = $this->createKeyPair();
        $this->writeFile(
            $kernelRoot . '/config/package-trust-root.json',
            json_encode([
                'version' => 1,
                'keys' => [[
                    'kid' => 'official-assembly-test',
                    'alg' => 'Ed25519',
                    'public_key' => base64_encode($keys['public']),
                ]],
                'revoked_kids' => [],
            ], JSON_THROW_ON_ERROR),
        );

        $releaseId = 'rel-20261222';
        $active = $hostRoot . '/config/plugin/sandadmin/assembly/releases/' . $releaseId;
        $this->mkdir($active . '/translations');
        $files = [
            'routes.json' => '{}',
            'plugin-routes.json' => '{"routes":["plugin/sandadmin/config/route.php"]}',
            'permissions.json' => '{}',
            'permission-tree.json' => '{}',
            'errors.json' => '{}',
            'mcp-tools.json' => '{}',
            'connection-budget.json' => '{}',
            'frontend-manifest.json' => '{}',
            'PluginHttpInvoker.php' => "<?php\n",
            'translations/zh_CN.json' => '{}',
        ];
        foreach ($files as $path => $content) {
            $this->writeFile($active . '/' . $path, $content);
        }

        $artifactPaths = array_keys($files);
        sort($artifactPaths, SORT_STRING);
        $digests = [];
        foreach ($artifactPaths as $path) {
            $digest = hash_file('sha256', $active . '/' . $path);
            self::assertIsString($digest);
            $digests[$path] = $digest;
        }
        $contractHash = hash_file('sha256', $kernelRoot . '/contract/openapi.yaml');
        self::assertIsString($contractHash);
        $manifest = [
            'release_id' => $releaseId,
            'kernel_version' => '1.0.0',
            'kernel_api_version' => '1.0.0',
            'generator_version' => 'test-generator',
            'host_contract_sha256' => $contractHash,
            'plugin_set_sha256' => hash('sha256', 'plugin-set'),
            'plugin_versions' => [],
            'plugin_manifest_sha256' => hash('sha256', 'plugin-manifest'),
            'artifact_paths' => $artifactPaths,
            'artifact_sha256' => $digests,
            'build_kind' => 'compiled',
        ];
        $manifest['signature'] = [
            'alg' => 'Ed25519',
            'kid' => 'official-assembly-test',
            'sig' => base64_encode(sodium_crypto_sign_detached($this->canonicalJson($manifest), $keys['secret'])),
        ];
        $this->writeFile($active . '/assembly-manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $this->writeFile(
            $hostRoot . '/config/plugin/sandadmin/assembly/current.json',
            json_encode(['release_id' => $releaseId], JSON_THROW_ON_ERROR),
        );

        $paths = KernelPaths::fromHostRoot(
            $hostRoot,
            options: new KernelPathOptions(assemblyEnabled: true, readEnvironment: false),
        );

        return ['host' => $hostRoot, 'paths' => $paths, 'active' => $active];
    }

    /** @return array{public: string, secret: non-empty-string} */
    private function createKeyPair(): array
    {
        $pair = sodium_crypto_sign_keypair();

        return [
            'public' => sodium_crypto_sign_publickey($pair),
            'secret' => self::nonEmptyString(sodium_crypto_sign_secretkey($pair)),
        ];
    }


    /** @return non-empty-string */
    private static function nonEmptyString(string $value): string
    {
        if ($value === '') {
            self::fail('预期字符串不能为空');
        }

        return $value;
    }

    /** @param array<string, mixed> $payload */
    private function canonicalJson(array $payload): string
    {
        $json = json_encode($this->sortRecursive($payload), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        self::assertIsString($json);

        return $json;
    }

    /**
     * @param array<mixed, mixed> $value
     * @return array<mixed, mixed>
     */
    private function sortRecursive(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->sortRecursive($item);
            }
        }

        return $value;
    }

    private function createScratchDir(string $prefix): string
    {
        $base = rtrim(sys_get_temp_dir(), '/\\') . '/' . $prefix . bin2hex(random_bytes(6));
        $this->mkdir($base);
        $canonical = realpath($base);
        $resolved = is_string($canonical) ? $canonical : $base;
        $this->scratchDirs[] = $resolved;

        return $resolved;
    }

    private function mkdir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            self::fail('无法创建目录：' . $dir);
        }
    }

    private function writeFile(string $file, string $content): void
    {
        $this->mkdir(dirname($file));
        if (file_put_contents($file, $content) === false) {
            self::fail('无法写入文件：' . $file);
        }
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $entries = scandir($path);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $this->removeTree($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }
}
