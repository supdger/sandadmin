<?php

declare(strict_types=1);

namespace PlcAcceptance;

use ZipArchive;

final class FixtureBuilder
{
    private readonly string $root;

    private readonly string $workDir;

    /** @var array<string, mixed>|null */
    private ?array $catalog = null;

    /** @var array<string, array{zip:string,signature:string,sha256:string}> */
    private array $packages = [];

    public function __construct(?string $root = null)
    {
        $this->root = $root ?? dirname(__DIR__);
        $this->workDir = sys_get_temp_dir() . '/sand-plc-fixtures-' . getmypid();
        if (!is_dir($this->workDir) && !mkdir($this->workDir, 0700, true) && !is_dir($this->workDir)) {
            throw new \RuntimeException('无法创建夹具临时目录');
        }
    }

    public function cleanup(): void
    {
        $this->removeTree($this->workDir);
    }

    /** @return array<string, mixed> */
    public function catalog(): array
    {
        if ($this->catalog !== null) {
            return $this->catalog;
        }
        $file = $this->root . '/fixtures/catalog.json';
        $raw = file_get_contents($file);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            throw new \RuntimeException('夹具目录 JSON 无法解析');
        }
        $this->catalog = $decoded;

        return $decoded;
    }

    /** @return list<string> */
    public function validate(): array
    {
        $problems = [];
        try {
            $catalog = $this->catalog();
        } catch (\Throwable $error) {
            return [$error->getMessage()];
        }
        $plugins = $catalog['plugins'] ?? null;
        if (!is_array($plugins) || count($plugins) !== 3) {
            $problems[] = '夹具必须正好定义 main/base/dependent 三个插件';

            return $problems;
        }
        foreach (['main', 'base', 'dependent'] as $key) {
            $plugin = $plugins[$key] ?? null;
            if (!is_array($plugin)) {
                $problems[] = '缺少夹具插件 ' . $key;
                continue;
            }
            $problems = array_merge($problems, $this->validatePlugin($key, $plugin));
        }
        foreach (['pgsql', 'mysql'] as $dialect) {
            $contract = $this->root . '/fixtures/sql/' . $dialect . '/schema-contract.json';
            $decoded = json_decode((string) file_get_contents($contract), true);
            if (!is_array($decoded) || ($decoded['dialect'] ?? null) !== $dialect || !is_array($decoded['objects'] ?? null) || $decoded['objects'] === []) {
                $problems[] = $dialect . ' 夹具 schema-contract.json 不合法';
            }
        }

        return $problems;
    }

    public function app(string $key): string
    {
        return (string) $this->plugin($key)['app'];
    }

    public function tablePrefix(string $key): string
    {
        return (string) $this->plugin($key)['table_prefix'];
    }

    public function businessTable(string $key): string
    {
        return (string) $this->plugin($key)['business_table'];
    }

    public function markerTable(string $key): string
    {
        return (string) ($this->plugin($key)['marker_table'] ?? $this->tablePrefix($key) . 'marker');
    }

    /** @return array<string, string> */
    public function requires(string $key): array
    {
        $requires = $this->plugin($key)['requires'] ?? [];

        return is_array($requires) ? $requires : [];
    }

    /** @return list<string> */
    public function versions(string $key): array
    {
        $versions = $this->plugin($key)['versions'] ?? [];

        return is_array($versions) ? array_keys($versions) : [];
    }

    /** @return array<string, mixed> */
    public function plugin(string $key): array
    {
        $plugin = $this->catalog()['plugins'][$key] ?? null;
        if (!is_array($plugin)) {
            throw new \RuntimeException('未知夹具插件 ' . $key);
        }

        return $plugin;
    }

    /** @return array{zip:string,signature:string,sha256:string} */
    public function package(string $key, string $version): array
    {
        $cacheKey = $key . '@' . $version;
        if (isset($this->packages[$cacheKey])) {
            return $this->packages[$cacheKey];
        }
        $plugin = $this->plugin($key);
        $versions = $plugin['versions'] ?? [];
        if (!is_array($versions) || !isset($versions[$version]) || !is_array($versions[$version])) {
            throw new \RuntimeException('夹具插件 ' . $key . ' 没有版本 ' . $version);
        }
        $app = (string) $plugin['app'];
        $zipFile = $this->workDir . '/' . $app . '-' . $version . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('无法创建夹具 ZIP');
        }
        $manifest = $this->manifest($key, $version);
        $zip->addFromString('manifest.json', $this->json($manifest));
        $zip->addFromString('composer.lock', $this->json([
            'content_hash' => hash('sha256', $app . '@' . $version),
            'packages' => [],
            'packages-dev' => [],
            'platform' => ['php' => '>=8.4'],
        ]));
        $zip->addFromString('sbom.cdx.json', $this->json([
            'bomFormat' => 'CycloneDX',
            'specVersion' => '1.6',
            'version' => 1,
            'metadata' => ['component' => ['type' => 'application', 'name' => $app, 'version' => $version]],
            'components' => [],
        ]));
        $zip->addFromString('LICENSE', "MIT License\n\nCopyright (c) 2026 SandAdmin acceptance fixture\n");
        $base = 'plugin/' . $app . '/';
        $compact = (string) $plugin['compact'];
        $zip->addFromString($base . 'src/Probe.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace plugin\\" . $compact . "\\src;\n\nfinal class Probe\n{\n    public static function version(): string\n    {\n        return '" . $version . "';\n    }\n}\n");
        $zip->addFromString($base . 'contract/openapi.yaml', "openapi: 3.1.0\ninfo: {title: acceptance fixture, version: '" . $version . "'}\npaths: {}\n");
        $zip->addFromString($base . 'config/route.php', "<?php\n\nreturn [];\n");
        $zip->addFromString($base . 'plugin-web/' . $app . '/index.js', "export default {name: '" . $app . "', version: '" . $version . "'};\n");
        foreach (['pgsql', 'mysql'] as $dialect) {
            $zip->addFromString($base . 'database/migrations/' . $dialect . '/schema-contract.json', (string) file_get_contents($this->root . '/fixtures/sql/' . $dialect . '/schema-contract.json'));
            foreach ($versions[$version] as $migration) {
                $name = $app . '-' . $migration . '.sql';
                $sql = file_get_contents($this->root . '/fixtures/sql/' . $dialect . '/' . $name);
                if (!is_string($sql) || trim($sql) === '') {
                    throw new \RuntimeException('夹具迁移缺失 ' . $dialect . '/' . $name);
                }
                $zip->addFromString($base . 'database/migrations/' . $dialect . '/' . $migration . '.sql', $sql);
            }
        }
        $zip->close();

        $signatureFile = $zipFile . '.sig';
        $this->signFixture($zipFile, $signatureFile);
        $built = ['zip' => $zipFile, 'signature' => $signatureFile, 'sha256' => (string) hash_file('sha256', $zipFile)];
        $this->packages[$cacheKey] = $built;

        return $built;
    }

    /** @return array<string, mixed> */
    private function manifest(string $key, string $version): array
    {
        $plugin = $this->plugin($key);
        $app = (string) $plugin['app'];
        $compact = (string) $plugin['compact'];
        $prefix = (string) $plugin['table_prefix'];
        $permissionDomain = substr($prefix, 0, -1);
        $manifest = [
            'app' => $app,
            'version' => $version,
            'kernel_api_min' => '1.0.0',
            'databases' => ['pgsql', 'mysql'],
            'database_requirements' => [
                'pgsql' => ['min_version' => '15', 'extensions' => ['required' => [], 'optional' => []]],
                'mysql' => ['min_version' => '8.4', 'extensions' => ['required' => [], 'optional' => []]],
            ],
            'namespace' => 'plugin\\' . $compact . '\\src\\',
            'source_dir' => 'src',
            'table_prefix' => $prefix,
            'migrations' => [
                'namespace' => 'plugin\\' . $compact . '\\migrations',
                'directories' => [
                    'pgsql' => 'database/migrations/pgsql',
                    'mysql' => 'database/migrations/mysql',
                ],
            ],
            'permissions' => [$permissionDomain . ':entry:read'],
            'menus' => [],
            'frontend' => ['entry' => 'plugin-web/' . $app, 'route_prefix' => '/plugin/' . $app],
            'license' => 'MIT',
        ];
        $requires = $this->requires($key);
        if ($requires !== []) {
            $manifest['requires'] = $requires;
        }

        return $manifest;
    }

    /** @return list<string> */
    private function validatePlugin(string $key, array $plugin): array
    {
        $problems = [];
        $app = (string) ($plugin['app'] ?? '');
        if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $app) !== 1) {
            $problems[] = $key . ' app 命名不合法';
        }
        if (in_array($app, ['system', 'host', 'sandadmin', 'sand-admin', 'core', 'kernel', 'plugin', 'plugins', 'default', 'pgsql', 'mysql', 'public', 'admin', 'api', 'setup', 'health', 'auth', 'mcp', 'security', 'lifecycle'], true)) {
            $problems[] = $key . ' 占用保留字';
        }
        if (preg_match('/^sand_[a-z0-9_]+_$/', (string) ($plugin['table_prefix'] ?? '')) !== 1) {
            $problems[] = $key . ' 表前缀不合法';
        }
        $versions = $plugin['versions'] ?? null;
        if (!is_array($versions) || $versions === []) {
            return array_merge($problems, [$key . ' 缺少版本']);
        }
        foreach ($versions as $version => $migrations) {
            if (preg_match('/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/', (string) $version) !== 1) {
                $problems[] = $key . ' 版本号不合法：' . $version;
            }
            if (preg_match('/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/', (string) $version) === 1) {
                $manifest = $this->manifest($key, (string) $version);
                if (($manifest['source_dir'] ?? null) !== 'src'
                    || !is_array($manifest['databases'] ?? null)
                    || $manifest['databases'] === []
                    || preg_match('/^plugin\\\\[a-z0-9_]+\\\\src\\\\$/', (string) ($manifest['namespace'] ?? '')) !== 1
                    || !is_array($manifest['migrations']['directories'] ?? null)
                    || !isset($manifest['migrations']['directories']['pgsql'], $manifest['migrations']['directories']['mysql'])
                    || ($manifest['license'] ?? '') === '') {
                    $problems[] = $key . '@' . $version . ' 生成的 manifest 不满足 N00 必填契约';
                }
                if (array_key_exists('kernel_api_max', $manifest) && $manifest['kernel_api_max'] === '1.9.9') {
                    $problems[] = $key . '@' . $version . ' 使用凭空划定的 kernel_api_max';
                }
            }
            if (!is_array($migrations) || $migrations === []) {
                $problems[] = $key . '@' . $version . ' 缺少迁移';
                continue;
            }
            foreach ($migrations as $migration) {
                foreach (['pgsql', 'mysql'] as $dialect) {
                    $file = $this->root . '/fixtures/sql/' . $dialect . '/' . $app . '-' . $migration . '.sql';
                    $sql = is_file($file) ? file_get_contents($file) : false;
                    if (!is_string($sql) || trim($sql) === '') {
                        $problems[] = '迁移文件缺失或为空：' . $dialect . '/' . $app . '-' . $migration . '.sql';
                    }
                }
            }
        }

        return $problems;
    }

    private function signFixture(string $zipFile, string $signatureFile): void
    {
        if (!class_exists(\Sandadmin\Tests\Support\PackageSigningKit::class)) {
            $autoload = dirname($this->root, 3) . '/server/vendor/autoload.php';
            if (is_file($autoload)) {
                require_once $autoload;
            }
        }
        if (!class_exists(\Sandadmin\Tests\Support\PackageSigningKit::class)) {
            throw new \RuntimeException('缺少仓内 development-only 测试签名夹具，无法给 ZIP 做测试签名');
        }
        $bytes = file_get_contents($zipFile);
        if (!is_string($bytes)) {
            throw new \RuntimeException('无法读取夹具 ZIP 做签名');
        }
        \Sandadmin\Tests\Support\PackageSigningKit::writeSidecar(
            $signatureFile,
            \Sandadmin\Tests\Support\PackageSigningKit::TEST_KID,
            \Sandadmin\Tests\Support\PackageSigningKit::signWithTestKey($bytes),
        );
    }

    private function json(array $value): string
    {
        $encoded = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded)) {
            throw new \RuntimeException('夹具 JSON 编码失败');
        }

        return $encoded . "\n";
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $items = scandir($path);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $child = $path . '/' . $item;
            if (is_dir($child) && !is_link($child)) {
                $this->removeTree($child);
            } else {
                unlink($child);
            }
        }
        rmdir($path);
    }
}
