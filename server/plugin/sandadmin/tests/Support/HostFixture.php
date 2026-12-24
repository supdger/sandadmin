<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use RuntimeException;

/** 临时宿主目录：写文件、建软链、生成并签署装配代次，用完整体删除。 */
final class HostFixture
{
    public const RELEASE_ID = 'rel-20261222';

    public readonly string $root;

    /** @var non-empty-string */
    private readonly string $secretKey;

    private readonly string $publicKey;

    public function __construct(string $prefix)
    {
        $base = rtrim(sys_get_temp_dir(), '/\\') . '/' . $prefix . bin2hex(random_bytes(6));
        if (!mkdir($base, 0755, true)) {
            throw new RuntimeException('无法创建目录：' . $base);
        }
        $this->root = (string) realpath($base);
        $pair = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($pair);
        $this->publicKey = sodium_crypto_sign_publickey($pair);
    }

    public function write(string $path, string $content): void
    {
        $assembly = $this->insideAssembly($path);
        if ($assembly) {
            $this->makeAssemblyWritable();
        }
        $file = $this->root . '/' . $path;
        if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0755, true)) {
            throw new RuntimeException('无法创建目录：' . dirname($file));
        }
        if (file_put_contents($file, $content) === false) {
            throw new RuntimeException('无法写入文件：' . $file);
        }
        if ($assembly) {
            $this->makeAssemblyReadOnly();
        }
    }

    /** @param array<array-key, mixed> $data */
    public function writeJson(string $path, array $data): void
    {
        $this->write($path, json_encode($data, JSON_THROW_ON_ERROR));
    }

    /** @return array<array-key, mixed> */
    public function readJson(string $path): array
    {
        $data = json_decode((string) file_get_contents($this->root . '/' . $path), true, flags: JSON_THROW_ON_ERROR);

        return is_array($data) ? $data : [];
    }

    public function link(string $target, string $path): void
    {
        $assembly = $this->insideAssembly($path);
        if ($assembly) {
            $this->makeAssemblyWritable();
        }
        if (!symlink($target, $this->root . '/' . $path)) {
            throw new RuntimeException('无法创建软链：' . $path);
        }
        if ($assembly) {
            $this->makeAssemblyReadOnly();
        }
    }

    public function makeAssemblyWritable(): void
    {
        $this->chmodAssembly(0755, 0644);
    }

    public function makeAssemblyReadOnly(): void
    {
        $this->chmodAssembly(0555, 0444);
    }

    public function assemblyDir(): string
    {
        return $this->root . '/config/plugin/sandadmin/assembly';
    }

    public function activeDir(): string
    {
        return $this->assemblyDir() . '/releases/' . self::RELEASE_ID;
    }

    /** 建一个只有内核骨架、单条路由和完整签名代次的编译制品宿主。 */
    public function createAssemblyHost(): void
    {
        $this->write('plugin/sandadmin/src/.keep', '');
        $this->write('plugin/sandadmin/composer.json', '{"version":"1.0.0"}');
        $this->write('plugin/sandadmin/contract/openapi.yaml', "openapi: 3.1.0\n");
        $this->write('plugin/sandadmin/config/app.php', "<?php\nreturn ['enable' => true];\n");
        $this->write('plugin/sandadmin/config/route.php', "<?php\n");
        $this->write('config/app.php', "<?php\nreturn [];\n");
        $this->write('build-manifest.json', '{"build_kind":"compiled"}');
        $this->writeJson('plugin/sandadmin/config/package-trust-root.json', [
            'version' => 1,
            'keys' => [['kid' => 'assembly-test', 'alg' => 'Ed25519', 'public_key' => base64_encode($this->publicKey)]],
            'revoked_kids' => [],
        ]);
        $this->signAssembly(['plugin/sandadmin/config/route.php']);
    }

    /**
     * 按磁盘现状登记宿主文件并签署代次；$omit 中的文件故意不登记。
     *
     * @param list<string> $routes
     * @param list<string> $extraFiles
     * @param list<string> $omit
     */
    public function signAssembly(array $routes, array $extraFiles = [], array $omit = [], string $releaseId = self::RELEASE_ID): void
    {
        $active = 'config/plugin/sandadmin/assembly/releases/' . $releaseId;
        $members = [
            'PluginHttpInvoker.php' => "<?php\n",
            'connection-budget.json' => '{}',
            'errors.json' => '{}',
            'frontend-manifest.json' => '{}',
            'mcp-tools.json' => '{}',
            'permission-tree.json' => '{}',
            'permissions.json' => '{}',
            'plugin-routes.json' => json_encode(['routes' => $routes], JSON_THROW_ON_ERROR),
            'routes.json' => '{}',
            'translations/zh_CN.json' => '{}',
        ];
        $memberDigests = [];
        foreach ($members as $path => $content) {
            $this->write($active . '/' . $path, $content);
            $memberDigests[$path] = hash('sha256', $content);
        }
        $hostDigests = [];
        foreach (array_diff([...$this->configPhpFiles(), ...$extraFiles], $omit) as $path) {
            $hostDigests[$path] = (string) hash_file('sha256', $this->root . '/' . $path);
        }
        $this->writeManifest([
            'release_id' => $releaseId,
            'kernel_version' => '1.0.0',
            'kernel_api_version' => '1.0.0',
            'generator_version' => 'test-generator',
            'host_contract_sha256' => (string) hash_file('sha256', $this->root . '/plugin/sandadmin/contract/openapi.yaml'),
            'plugin_set_sha256' => hash('sha256', 'plugin-set'),
            'plugin_versions' => [],
            'plugin_manifest_sha256' => hash('sha256', 'plugin-manifest'),
            'artifact_paths' => array_keys($members),
            'artifact_sha256' => $memberDigests,
            'host_file_sha256' => $hostDigests,
            'build_kind' => 'compiled',
        ], $releaseId);
        $this->writeJson('config/plugin/sandadmin/assembly/current.json', ['release_id' => $releaseId]);
        $this->makeAssemblyReadOnly();
    }

    /** @param array<string, mixed> $manifest */
    public function writeManifest(array $manifest, string $releaseId = self::RELEASE_ID): void
    {
        unset($manifest['signature']);
        $payload = json_encode(self::sortKeys($manifest), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $manifest['signature'] = [
            'alg' => 'Ed25519',
            'kid' => 'assembly-test',
            'sig' => base64_encode(sodium_crypto_sign_detached($payload, $this->secretKey)),
        ];
        $this->writeJson('config/plugin/sandadmin/assembly/releases/' . $releaseId . '/assembly-manifest.json', $manifest);
    }

    public function remove(string $path = ''): void
    {
        $assembly = $path !== '' && $this->insideAssembly($path);
        if ($assembly) {
            $this->makeAssemblyWritable();
        }
        self::removeTree($path === '' ? $this->root : $this->root . '/' . $path);
        if ($assembly) {
            $this->makeAssemblyReadOnly();
        }
    }

    private function insideAssembly(string $path): bool
    {
        return str_starts_with(str_replace('\\', '/', $path), 'config/plugin/sandadmin/assembly/');
    }

    private function chmodAssembly(int $dirMode, int $fileMode): void
    {
        $root = $this->assemblyDir();
        if (!is_dir($root)) {
            return;
        }
        self::chmodTree($root, $dirMode, $fileMode);
    }

    private static function chmodTree(string $path, int $dirMode, int $fileMode): void
    {
        if (is_link($path)) {
            return;
        }
        if (is_file($path)) {
            chmod($path, $fileMode);

            return;
        }
        chmod($path, $dirMode);
        foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
            self::chmodTree($path . '/' . $entry, $dirMode, $fileMode);
        }
    }

    /** @return list<string> */
    private function configPhpFiles(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $path = substr($file->getPathname(), strlen($this->root) + 1);
            if (preg_match('#^(config|plugin/[^/]+/config)/#', $path) === 1 && !str_contains($path, '/assembly/releases/')) {
                $files[] = $path;
            }
        }
        sort($files, SORT_STRING);

        return $files;
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    private static function sortKeys(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(static fn (mixed $item): mixed => is_array($item) ? self::sortKeys($item) : $item, $value);
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        chmod($path, 0755);
        foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
            self::removeTree($path . '/' . $entry);
        }
        rmdir($path);
    }
}
