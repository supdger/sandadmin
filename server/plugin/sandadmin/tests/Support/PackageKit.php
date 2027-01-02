<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Module\Package\PackageMigrationSql;
use Sandadmin\Module\Package\PluginNamingGuard;

/** 测试用打包助手：在临时目录现场打插件 zip，不依赖构建链。 */
final class PackageKit
{
    /**
     * 把夹具插件目录整体打进 zip 的 plugin/<app>/ 子树，
     * 另在 zip 根写 manifest.json（缺省读夹具自身的清单）。
     *
     * @param array<string, string> $entries 追加条目：zip 内路径 => 文本内容
     */
    public static function fixtureZip(string $file, string $app, ?string $manifest = null, array $entries = []): void
    {
        if ($manifest === null) {
            $raw = file_get_contents(self::fixtureDir($app) . '/manifest.json');
            if (!is_string($raw)) {
                throw new \RuntimeException('无法读取夹具清单');
            }
            $manifest = $raw;
        }
        $entries = array_merge(self::releaseSupplyEntries($app), $entries);
        $entries['manifest.json'] = $manifest;

        $zip = self::openZip($file);
        self::addReleaseTree($zip, self::fixtureDir($app), 'plugin/' . $app);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
    }

    /**
     * 给任意插件标识打一个符合标准发行包布局的最小包。
     *
     * @param array<string, mixed> $overrides 覆盖或追加的清单字段
     * @param array<string, string> $entries 追加条目：zip 内路径 => 文本内容
     */
    public static function releaseZip(string $file, string $app, array $overrides = [], array $entries = []): void
    {
        $manifest = json_encode($overrides + [
            'app' => $app,
            'version' => '0.1.0',
            'kernel_api_min' => '1.0.0',
            'kernel_api_max' => '1.9.9',
            'databases' => ['pgsql', 'mysql'],
            'namespace' => PluginNamingGuard::expectedPhpNamespace($app),
            'source_dir' => 'src',
            'table_prefix' => PluginNamingGuard::expectedTablePrefix($app),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $namespace = rtrim(PluginNamingGuard::expectedPhpNamespace($app), '\\');
        self::makeZip($file, $entries + self::releaseSupplyEntries($app) + [
            'manifest.json' => $manifest,
            'plugin/' . $app . '/src/Probe.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace};\n\nfinal class Probe\n{\n}\n",
            'plugin/' . $app . '/contract/openapi.yaml' => "openapi: 3.1.0\ninfo: {title: {$app}, version: \"0.1\"}\npaths: {}\n",
        ]);
    }

    /**
     * @param array<string, string> $entries zip 内路径 => 文本内容
     * @param string $archiveComment zip 归档注释：真实增大文件体积的合法 padding
     *        （EOCD 注释上限 65535 字节），测试 archive amplification 稀释口径用
     */
    public static function makeZip(string $file, array $entries, string $archiveComment = ''): void
    {
        $zip = self::openZip($file);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        if ($archiveComment !== '') {
            $zip->setArchiveComment($archiveComment);
        }
        $zip->close();
    }

    /**
     * 机械改写 zip 头里指定条目的 uncompressed size 字段（本地头与中央目录都改），
     * 模拟中央目录声明说谎的恶意包：条目内容不变，CRC 仍对得上实际数据。
     * 只用于测试，fakeSize 须落在 uint32 内。
     */
    public static function forgeEntrySize(string $file, string $entry, int $fakeSize): void
    {
        $raw = file_get_contents($file);
        if (!is_string($raw)) {
            throw new \RuntimeException('无法读取测试 zip：' . $file);
        }
        $patched = 0;
        // 本地文件头 PK\x03\x04：uncompressed size 在头偏移 22，名字在偏移 30
        $patched += self::patchHeaders($raw, "PK\x03\x04", 22, 26, 30, $entry, $fakeSize);
        // 中央目录 PK\x01\x02：uncompressed size 在头偏移 24，名字在偏移 46
        $patched += self::patchHeaders($raw, "PK\x01\x02", 24, 28, 46, $entry, $fakeSize);
        if ($patched === 0) {
            throw new \RuntimeException('测试 zip 中找不到条目头：' . $entry);
        }
        if (file_put_contents($file, $raw) === false) {
            throw new \RuntimeException('无法写回伪造后的测试 zip');
        }
    }

    /**
     * 机械改写 zip 头里指定条目的 compressed size 字段（本地头与中央目录都改）。
     * deflate 流自带结束标记，comp_size 改大不影响 ZipArchive 解压——
     * 所以它是攻击者可控字段，测试压缩比分母不得依赖它。
     */
    public static function forgeEntryCompSize(string $file, string $entry, int $fakeSize): void
    {
        $raw = file_get_contents($file);
        if (!is_string($raw)) {
            throw new \RuntimeException('无法读取测试 zip：' . $file);
        }
        // 本地文件头 comp_size 在头偏移 18，中央目录在头偏移 20
        $patched = self::patchHeaders($raw, "PK\x03\x04", 18, 26, 30, $entry, $fakeSize)
            + self::patchHeaders($raw, "PK\x01\x02", 20, 28, 46, $entry, $fakeSize);
        if ($patched === 0) {
            throw new \RuntimeException('测试 zip 中找不到条目头：' . $entry);
        }
        if (file_put_contents($file, $raw) === false) {
            throw new \RuntimeException('无法写回伪造后的测试 zip');
        }
    }

    /**
     * 扫描给定签名的所有头，名字匹配的条目把 uncompressed size 改写为 fakeSize。
     * 返回改写的头数；按引用直接改 $raw。
     */
    private static function patchHeaders(
        string &$raw,
        string $signature,
        int $sizeOffset,
        int $nameLengthOffset,
        int $nameOffset,
        string $entry,
        int $fakeSize,
    ): int {
        $patched = 0;
        $position = 0;
        $length = strlen($raw);
        while (($found = strpos($raw, $signature, $position)) !== false) {
            $position = $found + 1;
            if ($found + $nameOffset > $length) {
                continue;
            }
            $nameLength = unpack('vlen', substr($raw, $found + $nameLengthOffset, 2));
            if (!is_array($nameLength) || !is_int($nameLength['len'])) {
                continue;
            }
            $name = substr($raw, $found + $nameOffset, $nameLength['len']);
            if ($name !== $entry) {
                continue;
            }
            $raw = substr_replace($raw, pack('V', $fakeSize), $found + $sizeOffset, 4);
            $patched++;
        }

        return $patched;
    }

    public static function fixtureDir(string $app): string
    {
        return self::repoRoot() . '/server/plugin/sandadmin/tests/Fixtures/plugin/' . $app;
    }

    public static function repoRoot(): string
    {
        return dirname(__DIR__, 5);
    }

    /** @param array<string, mixed>|null $overrides 覆盖字段；null 用夹具原清单 */
    public static function fixtureManifest(string $app, ?array $overrides = null): string
    {
        $raw = file_get_contents(self::fixtureDir($app) . '/manifest.json');
        if (!is_string($raw)) {
            throw new \RuntimeException('无法读取夹具清单');
        }
        if ($overrides === null) {
            return $raw;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \RuntimeException('夹具清单不是合法 JSON');
        }
        foreach ($overrides as $key => $value) {
            $data[$key] = $value;
        }
        $encoded = json_encode($data, JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            throw new \RuntimeException('无法编码覆盖后的清单');
        }

        return $encoded;
    }

    /**
     * 生成符合 N02 结构契约的迁移 schema-contract.json 测试样本：
     * 文件名、sha256 与 steps 全部由真实 SQL 计算，不写假的占位结构。
     *
     * @param array<string, string> $sqlFiles 文件名 => SQL 内容
     * @param list<string> $managedObjects
     * @param array<string, array<string, mixed>> $objectsByVersion 版本 => objects 快照
     */
    public static function migrationSchemaContract(
        string $app,
        string $driver,
        array $sqlFiles,
        array $managedObjects,
        array $objectsByVersion = [],
    ): string {
        $files = [];
        $versions = [
            '0000' => [
                'complete' => true,
                'evidence' => 'phpunit-empty-boundary',
                'objects' => new \stdClass(),
            ],
        ];
        $downTerminal = [];
        foreach ($sqlFiles as $name => $sql) {
            if (preg_match('/^(\d{4})_[a-z0-9_]+(\.down)?\.sql$/', $name, $match) !== 1) {
                throw new \RuntimeException('测试迁移文件名不规范：' . $name);
            }
            $version = $match[1];
            $direction = str_ends_with($name, '.down.sql') ? 'down' : 'up';
            $files[$version] ??= ['up' => null, 'down' => null];
            $files[$version][$direction] = [
                'name' => $name,
                'sha256' => hash('sha256', $sql),
                'steps' => PackageMigrationSql::steps($sql),
            ];
            if ($direction === 'down') {
                $downTerminal[$version] = str_pad((string) ((int) $version - 1), 4, '0', STR_PAD_LEFT);
            }
            $versions[$version] ??= [
                'complete' => true,
                'objects' => $objectsByVersion[$version] ?? self::defaultMigrationObjects($driver, $managedObjects, $sqlFiles),
            ];
        }

        return json_encode([
            'format_version' => 1,
            'dialect' => $driver === 'mysql' ? 'mysql' : 'postgres',
            'namespaces' => [
                $app => [
                    'managed_objects' => $managedObjects,
                    'down_terminal' => $downTerminal === [] ? new \stdClass() : $downTerminal,
                    'files' => $files,
                    'versions' => $versions,
                ],
            ],
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
    }

    /**
     * 生成形状贴近 N02 参考库导出的版本快照。这里不是执行结构 diff，
     * 只让通过样本具备真实清单的列、约束、索引、触发器与序列字段。
     *
     * @param list<string> $managedObjects
     * @param array<string, string> $sqlFiles
     * @return array<string, mixed>
     */
    private static function defaultMigrationObjects(string $driver, array $managedObjects, array $sqlFiles): array
    {
        $objects = [];
        foreach ($managedObjects as $key) {
            if (str_starts_with($key, 'sequence:')) {
                $objects[$key] = [
                    'type' => 'sequence',
                    'increment' => '1',
                    'min' => '1',
                    'max' => '9223372036854775807',
                    'start' => '1',
                    'cache' => '1',
                    'cycle' => false,
                    'owned_by_table' => null,
                    'owned_by_column' => null,
                ];
                continue;
            }
            if (!str_starts_with($key, 'table:')) {
                continue;
            }
            $table = substr($key, (int) strrpos($key, '.') + 1);
            $createSql = self::findCreateTableSql($sqlFiles, $table);
            $columns = $createSql === null ? [] : self::columnsFromCreateSql($createSql, $driver);
            $primaryColumns = [];
            foreach ($columns as $name => $column) {
                if (($column['primary'] ?? false) === true) {
                    $primaryColumns[] = $name;
                }
                unset($column['primary']);
                $columns[$name] = $column;
            }
            $constraints = new \stdClass();
            $indexes = new \stdClass();
            if ($primaryColumns !== []) {
                [$constraints, $indexes] = self::primaryKeyObjects($driver, $table, $primaryColumns);
            }
            if ($driver === 'mysql') {
                $objects[$key] = [
                    'type' => 'table',
                    'engine' => 'InnoDB',
                    'collation' => 'utf8mb4_bin',
                    'comment' => null,
                    'columns' => $columns,
                    'constraints' => $constraints,
                    'indexes' => $indexes,
                    'triggers' => [],
                ];
            } else {
                $objects[$key] = [
                    'type' => 'table',
                    'relation_kind' => 'r',
                    'persistence' => 'p',
                    'comment' => null,
                    'columns' => $columns,
                    'constraints' => $constraints,
                    'indexes' => $indexes,
                    'triggers' => [],
                ];
            }
        }

        return $objects;
    }

    /** @param array<string, string> $sqlFiles */
    private static function findCreateTableSql(array $sqlFiles, string $table): ?string
    {
        foreach ($sqlFiles as $sql) {
            if (preg_match('/^CREATE\s+(?:UNLOGGED\s+)?TABLE\s+`?' . preg_quote($table, '/') . '`?\s*\(/im', $sql) === 1) {
                return $sql;
            }
        }

        return null;
    }

    /**
     * 解析测试样本里的简单 CREATE TABLE 列清单；遇复杂定义只取能可靠识别的列。
     *
     * @return array<string, array<string, mixed>>
     */
    private static function columnsFromCreateSql(string $sql, string $driver): array
    {
        if (preg_match('/\((.*)\)/s', $sql, $match) !== 1) {
            return [];
        }
        $columns = [];
        foreach (explode(',', $match[1]) as $part) {
            $part = trim($part);
            if ($part === '' || preg_match('/^(PRIMARY|UNIQUE|FOREIGN|CHECK|CONSTRAINT)\b/i', $part) === 1) {
                continue;
            }
            if (preg_match('/^[`" ]*([a-z_][a-z0-9_]*)[`" ]+\s*([a-zA-Z]+(?:\s*\([^)]*\))?)/', $part, $columnMatch) !== 1) {
                continue;
            }
            $name = strtolower($columnMatch[1]);
            $type = strtolower(preg_replace('/\s+/', '', $columnMatch[2]) ?? $columnMatch[2]);
            if ($driver !== 'mysql' && $type === 'int') {
                $type = 'integer';
            }
            $primary = preg_match('/\bPRIMARY\s+KEY\b/i', $part) === 1;
            $column = [
                'type' => $type,
                'nullable' => !$primary && preg_match('/\bNOT\s+NULL\b/i', $part) !== 1,
                'default' => null,
                'collation' => null,
                'comment' => null,
                'primary' => $primary,
            ];
            if ($driver === 'mysql') {
                $column['extra'] = '';
                $column['generation'] = null;
            } else {
                $column['identity'] = '';
                $column['generated'] = '';
            }
            $columns[$name] = $column;
        }

        return $columns;
    }

    /**
     * @param list<string> $columns
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private static function primaryKeyObjects(string $driver, string $table, array $columns): array
    {
        $columnNames = implode(', ', $columns);
        if ($driver === 'mysql') {
            $keys = [];
            foreach ($columns as $column) {
                $keys[] = ['column' => $column, 'direction' => 'A', 'expression' => null, 'prefix_length' => null];
            }

            return [
                [
                    'PRIMARY' => [
                        'type' => 'primary_key',
                        'columns' => $columns,
                        'referenced_table' => null,
                        'referenced_columns' => [],
                        'update_rule' => null,
                        'delete_rule' => null,
                        'check_clause' => null,
                        'enforced' => true,
                    ],
                ],
                [
                    'PRIMARY' => [
                        'type' => 'btree',
                        'unique' => true,
                        'visible' => true,
                        'keys' => $keys,
                    ],
                ],
            ];
        }

        $name = $table . '_pkey';

        return [
            [
                $name => [
                    'type' => 'primary_key',
                    'definition' => 'PRIMARY KEY (' . $columnNames . ')',
                    'referenced_table' => null,
                    'deferrable' => false,
                    'initially_deferred' => false,
                    'validated' => true,
                ],
            ],
            [
                $name => [
                    'definition' => 'CREATE UNIQUE INDEX ' . $name . ' ON public.' . $table . ' USING btree (' . $columnNames . ')',
                    'method' => 'btree',
                    'predicate' => null,
                    'primary' => true,
                    'unique' => true,
                    'valid' => true,
                    'ready' => true,
                ],
            ],
        ];
    }

    /** @return array<string, string> */
    private static function releaseSupplyEntries(string $app): array
    {
        return [
            'composer.lock' => json_encode([
                'content-hash' => str_repeat('a', 32),
                'packages' => [],
                'packages-dev' => [],
            ], JSON_THROW_ON_ERROR),
            'sbom.cdx.json' => json_encode([
                'bomFormat' => 'CycloneDX',
                'specVersion' => '1.5',
                'version' => 1,
                'metadata' => ['component' => ['name' => $app]],
                'components' => [],
            ], JSON_THROW_ON_ERROR),
            'LICENSE' => "MIT License\n\nTest fixture license text.\n",
        ];
    }

    /**
     * 夹具目录在磁盘上保留 kernel_api 旧布局，打进发行 zip 时按 D02 转成 src/：
     * 这样契约构建测试继续覆盖旧夹具，包准入测试拿到的却是真实标准发行布局。
     */
    private static function addReleaseTree(\ZipArchive $zip, string $dir, string $prefix): void
    {
        $items = scandir($dir);
        if ($items === false) {
            throw new \RuntimeException('无法读取目录 ' . $dir);
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..' || $item === 'manifest.json' || $item === 'manifest-bad.json') {
                continue;
            }
            $path = $dir . '/' . $item;
            $releaseItem = $item === 'app' ? 'src' : $item;
            if (is_dir($path)) {
                self::addReleaseTree($zip, $path, $prefix . '/' . $releaseItem);
                continue;
            }
            $content = file_get_contents($path);
            if (!is_string($content)) {
                throw new \RuntimeException('无法读取夹具文件 ' . $path);
            }
            if (str_ends_with($item, '.php')) {
                $content = str_replace('plugin\\sandhello\\app', 'plugin\\sandhello\\src', $content);
            }
            if (!$zip->addFromString($prefix . '/' . $releaseItem, $content)) {
                throw new \RuntimeException('无法加入 zip 条目 ' . $item);
            }
        }
    }

    private static function openZip(string $file): \ZipArchive
    {
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('无法创建测试 zip：' . $file);
        }

        return $zip;
    }

}
