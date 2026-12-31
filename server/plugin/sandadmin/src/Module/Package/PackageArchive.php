<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Infra\File\SafeFs;
use Sandadmin\Infra\File\SafeFsException;
use Symfony\Component\Yaml\Yaml;

/**
 * 发行 zip 的只读检查与解包（D02 / P0-08 / P0-14 / N06）。
 * 检查全在内存里读目录项与有界元数据，不 extractTo：条目逐个过白名单后
 * 才写到目标目录，zip slip、禁带内容、未登记载荷、保留命名空间与越权迁移均到不了文件系统。
 * M-03 口径：名单比较大小写归一；条目数/解压总大小/压缩比三条上限，
 * 任一命中即拒；条目逐条流式写出不整读入内存；落盘一律经 SafeFs
 * （根内限定 + lstat 拒软链 + 同目录临时文件 rename 原子写）；
 * 解包失败回收已写内容，回收失败随异常上报。
 */
final class PackageArchive
{
    /** 包内任何位置都不许出现的段名或文件名（比较前大小写归一）。 */
    private const BANNED_SEGMENTS = ['vendor', 'node_modules'];
    private const BANNED_FILES = ['install.sql', 'update.sql', 'uninstall.sql'];

    /** D02 标准发行包允许出现在 zip 根目录的白名单文件。 */
    private const ALLOWED_ROOT_FILES = [
        'manifest.json',
        'composer.lock',
        'sbom.cdx.json',
        'checksums.json',
        'license',
        'readme.md',
    ];

    /** D02 标准发行包必带的根目录文件（inspectStandardRelease 强校验）。 */
    private const REQUIRED_RELEASE_ROOT_FILES = [
        'manifest.json',
        'composer.lock',
        'sbom.cdx.json',
        'LICENSE',
    ];

    /** zip bomb 三条上限默认值；解压总大小按未压缩字节计。 */
    public const MAX_ENTRIES = 4096;
    public const MAX_TOTAL_BYTES = 536870912;
    public const MAX_RATIO = 100.0;

    /** manifest.json / composer.lock / sbom.cdx.json / 单份迁移 SQL 等有界元文件上限。 */
    private const MANIFEST_MAX_BYTES = 1048576;
    private const SUPPLY_CHAIN_MAX_BYTES = 4194304;
    private const INSPECTION_FILE_MAX_BYTES = 2097152;

    /**
     * 只读检查发行包：
     * - 校验 sha256（若提供）、zip 结构、zip bomb 三上限、路径穿越与禁带项；
     * - 解析并校验 manifest.json（含保留词、数据库要求、命名空间、表前缀与受控迁移声明）；
     * - 校验载荷布局（plugin/<app>/ 或兼容 server/），拦截未登记顶层载荷；
     * - 受控迁移白名单：未声明 migrations 却含 migrations 目录段，或迁移落于声明目录之外，
     *   仍返回 PLUGIN_MIGRATIONS_FORBIDDEN；声明合规时核验 schema-contract.json、命名与 SQL 所有权；
     * - 包内携带 composer.lock / sbom.cdx.json 时强制校验合法性（禁止空占位）；
     * - 扫描载荷内 PHP 文件命名空间，拦保留命名空间与越权命名空间。
     * 所有拒绝路径零副作用。
     *
     * @param array{max_entries?: int, max_total_bytes?: int, max_ratio?: float, require_standard_release?: bool} $limits
     *        测试用小上限；require_standard_release=true 启用 D02 标准发行包强门禁
     *
     * @return array{manifest: ?PluginPackageManifest, payload: ?string, problems: list<string>, error_code: ?string, entries?: list<array{index: int, name: string, kind: string}>}
     *         payload 是 zip 内插件目录前缀（plugin/<app>/ 或 server/）；entries 只在全部准入通过后返回，
     *         解包必须消费这同一份已验条目集合，避免验包与解包之间 TOCTOU
     */
    public static function inspect(string $zipFile, ?string $expectedSha256, array $limits = []): array
    {
        $empty = ['manifest' => null, 'payload' => null, 'problems' => [], 'error_code' => null];
        if (!is_file($zipFile)) {
            $empty['problems'][] = '安装包不存在：' . $zipFile;

            return $empty;
        }
        $problems = [];
        if ($expectedSha256 !== null) {
            $digest = hash_file('sha256', $zipFile);
            if (!is_string($digest) || !hash_equals(strtolower($expectedSha256), $digest)) {
                // 只说明完整性校验没过，不声称验签
                $problems[] = '安装包 sha256 校验未过';
            }
        }
        $zip = new \ZipArchive();
        if ($zip->open($zipFile, \ZipArchive::RDONLY) !== true) {
            return ['manifest' => null, 'payload' => null, 'problems' => array_merge($problems, ['安装包不是可读取的 zip 文件']), 'error_code' => null];
        }

        $maxEntries = $limits['max_entries'] ?? self::MAX_ENTRIES;
        if ($zip->numFiles > $maxEntries) {
            $entryCount = $zip->numFiles;
            $zip->close();

            return [
                'manifest' => null,
                'payload' => null,
                'problems' => array_merge($problems, [PackageText::message('archive_entry_count_exceeded', [
                    'count' => (string) $entryCount,
                    'max' => (string) $maxEntries,
                ])]),
                'error_code' => null,
            ];
        }
        $catalog = self::catalogEntries($zip);
        $names = $catalog['names'];
        $entries = $catalog['entries'];
        foreach ($catalog['problems'] as $issue) {
            $problems[] = $issue;
        }
        $limitArgs = [
            $maxEntries,
            $limits['max_total_bytes'] ?? self::MAX_TOTAL_BYTES,
            $limits['max_ratio'] ?? self::MAX_RATIO,
        ];
        $zipFileBytes = filesize($zipFile);
        if (!is_int($zipFileBytes) || $zipFileBytes <= 0) {
            $zip->close();

            return ['manifest' => null, 'payload' => null, 'problems' => array_merge($problems, ['无法测定安装包实际字节数']), 'error_code' => null];
        }
        foreach (self::limitProblems($zip, $limitArgs[0], $limitArgs[1], $limitArgs[2], $zipFileBytes) as $issue) {
            $problems[] = $issue;
        }
        if ($problems !== []) {
            $zip->close();

            return ['manifest' => null, 'payload' => null, 'problems' => $problems, 'error_code' => null];
        }

        $rawManifest = self::readEntryBounded($zip, 'manifest.json', self::MANIFEST_MAX_BYTES);
        if ($rawManifest === null) {
            $zip->close();

            return ['manifest' => null, 'payload' => null, 'problems' => ['zip 根缺少 manifest.json 或清单超过大小上限'], 'error_code' => null];
        }
        $parsed = PluginPackageManifest::parse($rawManifest);
        if ($parsed['manifest'] === null) {
            $zip->close();

            return [
                'manifest' => null,
                'payload' => null,
                'problems' => $parsed['problems'],
                'error_code' => $parsed['error_code'],
            ];
        }
        $manifest = $parsed['manifest'];
        $strictRelease = (bool) ($limits['require_standard_release'] ?? false);

        $hasPluginTree = false;
        $hasServerTree = false;
        foreach ($names as $name) {
            if (str_starts_with($name, 'plugin/' . $manifest->app . '/')) {
                $hasPluginTree = true;
            }
            if (str_starts_with($name, 'server/')) {
                $hasServerTree = true;
            }
        }
        $payload = null;
        $errorCode = null;
        if ($hasPluginTree && $hasServerTree) {
            $problems[] = '安装包同时携带 plugin/' . $manifest->app . '/ 与 server/ 两种载荷布局，无法判定';
        } elseif ($hasPluginTree) {
            $payload = 'plugin/' . $manifest->app . '/';
        } elseif ($hasServerTree) {
            if ($strictRelease) {
                $problems[] = PackageText::message('archive_standard_layout_required', ['app' => $manifest->app]);
                $errorCode = ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID;
            } else {
                $payload = 'server/';
            }
        } else {
            $problems[] = '安装包缺少插件载荷：既无 plugin/' . $manifest->app . '/ 也无 server/ 子树';
        }

        if ($payload !== null) {
            // 1. 禁止未登记载荷（顶层文件/目录严格白名单）
            $unregistered = self::unregisteredEntryProblems($names, $payload, $strictRelease, $manifest);
            if ($unregistered !== []) {
                $problems = array_merge($problems, $unregistered);
                $errorCode = ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID;
            }

            // 2. D02 标准发行包强门禁：必带根文件 + src/ 与 contract/ 目录
            if ($strictRelease) {
                $releaseProblems = self::standardReleaseStructureProblems($zip, $names, $payload);
                if ($releaseProblems !== []) {
                    $problems = array_merge($problems, $releaseProblems);
                    $errorCode ??= ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID;
                }
            }

            // 3. 受控迁移白名单与内容校验
            $migrationCheck = self::validateMigrations($zip, $names, $payload, $manifest);
            if ($migrationCheck['problems'] !== []) {
                $problems = array_merge($problems, $migrationCheck['problems']);
                $errorCode = $migrationCheck['error_code'] ?? $errorCode;
            }

            // 4. 供应链文件校验（标准模式必检；存在即检，禁止空占位）
            $supplyProblems = self::validateSupplyChainFiles($zip, $names, $strictRelease);
            if ($supplyProblems !== []) {
                $problems = array_merge($problems, $supplyProblems);
                $errorCode ??= ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID;
            }

            // 5. 载荷内 PHP 命名空间禁止清单与归属校验
            $nsCheck = self::validatePhpNamespaces($zip, $names, $payload, $manifest);
            if ($nsCheck['problems'] !== []) {
                $problems = array_merge($problems, $nsCheck['problems']);
                $errorCode ??= $nsCheck['error_code'];
            }
        }
        $zip->close();

        if ($problems !== []) {
            return ['manifest' => null, 'payload' => null, 'problems' => $problems, 'error_code' => $errorCode];
        }

        return [
            'manifest' => $manifest,
            'payload' => $payload,
            'problems' => [],
            'error_code' => null,
            'entries' => $entries,
        ];
    }

    /**
     * D02 标准发行包强门禁入口：
     * 强制要求 plugin/<app>/ 布局、src/ 与 contract/、根文件（manifest.json、composer.lock、
     * sbom.cdx.json、LICENSE）全部合法且非空占位，严禁未登记载荷。
     *
     * @param array{max_entries?: int, max_total_bytes?: int, max_ratio?: float} $limits
     * @return array{manifest: ?PluginPackageManifest, payload: ?string, problems: list<string>, error_code: ?string, entries?: list<array{index: int, name: string, kind: string}>}
     */
    public static function inspectStandardRelease(string $zipFile, ?string $expectedSha256, array $limits = []): array
    {
        $limits['require_standard_release'] = true;

        return self::inspect($zipFile, $expectedSha256, $limits);
    }

    /**
     * 把 payload 子树解到 $targetDir（相对路径逐个过白名单），
     * 并把 zip 根 manifest.json 写进 $targetDir/manifest.json。
     * 只在 inspect 通过后调用；IO 失败抛 RuntimeException。
     * 目标目录即本次解包的登记根：一切写入经 SafeFs 限定在根内，
     * 流式复制边写边计总字节，超上限即中止并回收整个目标目录，
     * 回收失败随异常消息上报。
     *
     * @param array{max_entries?: int, max_total_bytes?: int, max_ratio?: float} $limits
     *        测试用小上限；生产缺省走类常量
     * @param list<array{index: int, name: string, kind: string}> $validatedEntries
     *        inspect 同一份 zip 的已验条目集合；空集合一律拒绝，绝不重新扫包或接受另一份条目。
     */
    public static function unpack(
        string $zipFile,
        string $payloadPrefix,
        string $targetDir,
        PluginPackageManifest $manifest,
        array $limits = [],
        array $validatedEntries = [],
    ): void {
        $maxEntries = $limits['max_entries'] ?? self::MAX_ENTRIES;
        $maxTotalBytes = $limits['max_total_bytes'] ?? self::MAX_TOTAL_BYTES;
        $maxRatio = $limits['max_ratio'] ?? self::MAX_RATIO;
        $zipFileBytes = filesize($zipFile);
        if (!is_int($zipFileBytes) || $zipFileBytes <= 0) {
            throw new \RuntimeException('无法测定安装包实际字节数：' . $zipFile);
        }
        $zip = new \ZipArchive();
        if ($zip->open($zipFile, \ZipArchive::RDONLY) !== true) {
            throw new \RuntimeException('无法打开安装包：' . $zipFile);
        }
        try {
            $limitProblems = self::limitProblems($zip, $maxEntries, $maxTotalBytes, $maxRatio, $zipFileBytes);
            if ($limitProblems !== []) {
                throw new \RuntimeException('安装包超出解压上限：' . implode('；', $limitProblems));
            }
            $safe = SafeFs::open($targetDir, 0755);
            $totalBytes = 0;
            $entries = $validatedEntries;
            if ($entries === []) {
                throw new \RuntimeException(PackageText::message('archive_entry_set_required'));
            }
            if (count($entries) !== $zip->numFiles) {
                throw new \RuntimeException(PackageText::message('archive_entry_set_incomplete'));
            }
            $seenIndexes = [];
            foreach ($entries as $entry) {
                $index = $entry['index'];
                $name = $entry['name'];
                if ($index < 0 || $index >= $zip->numFiles || isset($seenIndexes[$index])) {
                    throw new \RuntimeException(PackageText::message('archive_entry_index_untrusted'));
                }
                $seenIndexes[$index] = true;
                $actualName = $zip->getNameIndex($index);
                if (!is_string($actualName) || !hash_equals($actualName, $name)) {
                    throw new \RuntimeException(PackageText::message('archive_entry_central_mismatch'));
                }
                if (self::baseEntryProblem($name) !== null) {
                    throw new \RuntimeException('安装包含非法条目：' . $name);
                }
                $type = self::entryType($zip, $index, $name);
                if ($type['problem'] !== null) {
                    throw new \RuntimeException($type['problem']);
                }
                if ($type['kind'] !== $entry['kind']) {
                    throw new \RuntimeException(PackageText::message('archive_entry_kind_mismatch', ['name' => $name]));
                }
                if (!str_starts_with($name, $payloadPrefix)) {
                    continue;
                }
                $relative = substr($name, strlen($payloadPrefix));
                if ($relative === '') {
                    continue;
                }
                if (self::isMigrationsEntry($name)
                    && ($manifest->migrations === null || !$manifest->migrations->coversRelativePath($relative))
                    && !($entry['kind'] === 'dir' && $manifest->migrations !== null && $manifest->migrations->coversContainerPath($relative))) {
                    throw new \RuntimeException(PackageText::message('archive_unpack_undeclared_migration', ['name' => $name]));
                }
                if ($entry['kind'] === 'dir') {
                    $safe->makeDir($relative, 0755);
                    continue;
                }
                $totalBytes = self::writeEntryStreamed(
                    $zip,
                    $index,
                    $name,
                    $safe,
                    $relative,
                    $totalBytes,
                    $maxTotalBytes,
                    $zipFileBytes,
                    $maxRatio,
                );
            }
            $rawManifest = self::readEntryBounded($zip, 'manifest.json', self::MANIFEST_MAX_BYTES);
            if ($rawManifest === null) {
                throw new \RuntimeException('zip 根缺少 manifest.json 或清单超过大小上限');
            }
            // 根清单与载荷同吃一锅预算：声明/实际复核、剩余额度硬切断、
            // 压缩比递增复核一项不少，防止 manifest 成预算外通道
            $manifestBytes = strlen($rawManifest);
            if ($totalBytes + $manifestBytes > $maxTotalBytes) {
                throw new \RuntimeException('解压总大小超过上限 ' . $maxTotalBytes . ' 字节（根清单计入同一预算）');
            }
            // 根清单覆盖 payload 内同名文件，落位后的声明以 zip 根为准
            $safe->writeBytes('manifest.json', $rawManifest, 0644, $maxTotalBytes - $totalBytes);
            $totalBytes += $manifestBytes;
            self::assertAmplificationWithin($totalBytes, $zipFileBytes, $maxRatio);
            $manifestStat = $zip->statName('manifest.json');
            if (is_array($manifestStat) && $manifestStat['size'] !== $manifestBytes) {
                throw new \RuntimeException(
                    'zip 条目声明尺寸 ' . $manifestStat['size'] . ' 与实际解压 ' . $manifestBytes . ' 字节不符：manifest.json',
                );
            }
        } catch (\Throwable $error) {
            // 失败回收：目标目录是本次解包独占的暂存根，整体清掉不留半成品
            self::discardTree($targetDir, $error);
        } finally {
            $zip->close();
        }
    }

    /**
     * zip bomb 三条上限预检（按 zip 目录项声明的尺寸）：
     * 条目数、解压后总大小、压缩比，任一命中即拒。
     * 压缩比口径是 archive amplification：声明解压总字节 / zip 文件真实字节数。
     * 头部 comp_size 同样是攻击者可控字段（deflate 流自带结束标记，改大不影响解压），
     * 一律不作安全分母。声明值只是快速预检，解包时另按实际字节递增复核。
     *
     * @return list<string>
     */
    private static function limitProblems(
        \ZipArchive $zip,
        int $maxEntries,
        int $maxTotalBytes,
        float $maxRatio,
        int $zipFileBytes,
    ): array {
        $problems = [];
        if ($zip->numFiles > $maxEntries) {
            $problems[] = PackageText::message('archive_entry_count_exceeded', [
                'count' => (string) $zip->numFiles,
                'max' => (string) $maxEntries,
            ]);
        }
        $totalSize = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!is_array($stat)) {
                continue;
            }
            $totalSize += $stat['size'];
        }
        if ($totalSize > $maxTotalBytes) {
            $problems[] = '解压后总大小 ' . $totalSize . ' 字节超过上限 ' . $maxTotalBytes;
        }
        if ($totalSize > 0 && $totalSize / $zipFileBytes > $maxRatio) {
            $problems[] = '压缩比 ' . round($totalSize / $zipFileBytes, 1) . ' 超过上限 ' . $maxRatio
                . '（archive amplification：声明解压字节 / zip 文件真实字节）';
        }

        return $problems;
    }

    /** 通用路径安全与禁带项检查（不含受控 migrations 白名单判定）。名单比较大小写归一。 */
    private static function baseEntryProblem(string $name): ?string
    {
        try {
            $segments = SafeFs::normalizeSegments($name);
        } catch (SafeFsException $error) {
            return 'zip 条目路径非法：' . $name . '（' . $error->getMessage() . '）';
        }
        $base = $segments[count($segments) - 1];
        $baseLower = strtolower($base);
        foreach ($segments as $segment) {
            if (str_ends_with($segment, '.') || str_ends_with($segment, ' ')) {
                return PackageText::message('archive_path_windows_tail', ['name' => $name]);
            }
            if (in_array(strtolower($segment), self::BANNED_SEGMENTS, true)) {
                return 'zip 条目含禁带目录 ' . $segment . '/：' . $name;
            }
        }
        if (in_array($baseLower, self::BANNED_FILES, true)) {
            return 'zip 条目含禁带迁移脚本：' . $name;
        }
        if (preg_match('/^\.env(\..*)?$/', $baseLower) === 1) {
            return 'zip 条目含环境配置：' . $name;
        }
        if (str_ends_with($baseLower, '.phar') || str_ends_with($baseLower, '.so')) {
            return 'zip 条目含编译产物：' . $name;
        }

        return null;
    }

    /**
     * 建立一次验包期间唯一可信的 zip 条目目录：
     * 逐条读取 POSIX external attributes，显式拒符号链接、FIFO/设备节点等非普通文件/目录；
     * 同时按大小写归一 + Windows 尾点/尾空格归一检查路径碰撞和文件/目录前缀冲突。
     *
     * @return array{
     *     entries: list<array{index: int, name: string, kind: string}>,
     *     names: list<string>,
     *     problems: list<string>
     * }
     */
    private static function catalogEntries(\ZipArchive $zip): array
    {
        $entries = [];
        $names = [];
        $problems = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            if (!is_string($name) || $name === '') {
                $problems[] = PackageText::message('archive_entry_name_invalid', ['index' => (string) $index]);
                continue;
            }
            $names[] = $name;
            $baseIssue = self::baseEntryProblem($name);
            if ($baseIssue !== null) {
                $problems[] = $baseIssue;
            }
            $type = self::entryType($zip, $index, $name);
            if ($type['problem'] !== null) {
                $problems[] = $type['problem'];
            }
            $entries[] = ['index' => $index, 'name' => $name, 'kind' => $type['kind'] ?? 'invalid'];
        }

        foreach (self::normalizedPathConflictProblems($entries) as $issue) {
            $problems[] = $issue;
        }

        return ['entries' => $entries, 'names' => $names, 'problems' => $problems];
    }

    /**
     * 识别 zip 条目类型。POSIX 类型位存在时必须与路径形态一致；
     * symlink（0120000）、FIFO、socket、字符/块设备一律拒收。
     *
     * @return array{kind: ?string, problem: ?string}
     */
    private static function entryType(\ZipArchive $zip, int $index, string $name): array
    {
        $opsys = 0;
        $attributes = 0;
        $hasAttributes = $zip->getExternalAttributesIndex($index, $opsys, $attributes);
        $isDirectoryName = str_ends_with($name, '/');
        if (!$hasAttributes) {
            return ['kind' => $isDirectoryName ? 'dir' : 'file', 'problem' => null];
        }
        if (!is_int($attributes)) {
            return ['kind' => null, 'problem' => PackageText::message('archive_entry_type_invalid', ['name' => $name])];
        }
        $type = ($attributes >> 16) & 0xF000;
        if ($type === 0) {
            return ['kind' => $isDirectoryName ? 'dir' : 'file', 'problem' => null];
        }
        if ($type === 0120000) {
            return ['kind' => null, 'problem' => PackageText::message('archive_entry_symlink', ['name' => $name])];
        }
        if ($type === 0100000 && !$isDirectoryName) {
            return ['kind' => 'file', 'problem' => null];
        }
        if ($type === 0040000 && $isDirectoryName) {
            return ['kind' => 'dir', 'problem' => null];
        }
        if ($type === 0100000 || $type === 0040000) {
            return ['kind' => null, 'problem' => PackageText::message('archive_entry_type_mismatch', ['name' => $name])];
        }

        return ['kind' => null, 'problem' => PackageText::message('archive_entry_type_invalid', ['name' => $name])];
    }

    /**
     * 规范化路径冲突：大小写碰撞、Windows 尾点/尾空格归一碰撞、文件与目录前缀冲突。
     * 目录条目是其后代条目的合法前缀，只有文件条目作前缀才是冲突。
     *
     * @param list<array{index: int, name: string, kind: string}> $entries
     * @return list<string>
     */
    private static function normalizedPathConflictProblems(array $entries): array
    {
        $records = [];
        foreach ($entries as $entry) {
            $key = self::canonicalEntryKey($entry['name']);
            if ($key === null) {
                continue;
            }
            $records[] = ['key' => $key, 'name' => $entry['name'], 'kind' => $entry['kind']];
        }
        usort($records, static fn(array $left, array $right): int => strcmp($left['key'], $right['key']));

        $problems = [];
        $reported = [];
        $count = count($records);
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $left = $records[$i];
                $right = $records[$j];
                if (!str_starts_with($right['key'], $left['key'])) {
                    break;
                }
                $exact = $right['key'] === $left['key'];
                $filePrefix = $left['kind'] === 'file' && str_starts_with($right['key'], $left['key'] . '/');
                if (!$exact && !$filePrefix) {
                    continue;
                }
                $pair = $left['key'] . "\0" . $right['key'];
                if (isset($reported[$pair])) {
                    continue;
                }
                $reported[$pair] = true;
                $problems[] = PackageText::message('archive_path_normalized_conflict', [
                    'first' => $left['name'],
                    'second' => $right['name'],
                ]);
            }
        }

        return $problems;
    }

    /** 准入冲突判定的归一键：小写，并按 Windows 语义去掉段尾点/空格。 */
    private static function canonicalEntryKey(string $name): ?string
    {
        try {
            $segments = SafeFs::normalizeSegments($name);
        } catch (SafeFsException) {
            return null;
        }
        $normalized = [];
        foreach ($segments as $segment) {
            $normalized[] = strtolower(rtrim($segment, '. '));
        }

        return implode('/', $normalized);
    }

    /**
     * 禁止未登记载荷：只允许受控根文件与已判定载荷前缀下的条目。
     *
     * @param list<string> $names
     * @return list<string>
     */
    private static function unregisteredEntryProblems(
        array $names,
        string $payloadPrefix,
        bool $strictRelease,
        PluginPackageManifest $manifest,
    ): array {
        $problems = [];
        foreach ($names as $name) {
            if (str_ends_with($name, '/') && ($name === 'plugin/' || $name === $payloadPrefix)) {
                continue;
            }
            if (str_starts_with($name, $payloadPrefix)) {
                if (!$strictRelease) {
                    continue;
                }
                $relative = substr($name, strlen($payloadPrefix));
                $allowedPayloadPrefixes = [
                    'src/',
                    'contract/',
                    'config/',
                    'database/migrations/',
                    'resource/',
                    'plugin-web/' . $manifest->app . '/',
                ];
                $allowedPayloadDirectories = [
                    'src/',
                    'contract/',
                    'config/',
                    'database/',
                    'database/migrations/',
                    'resource/',
                    'plugin-web/',
                    'plugin-web/' . $manifest->app . '/',
                ];
                $registered = str_ends_with($name, '/') && in_array($relative, $allowedPayloadDirectories, true);
                foreach ($allowedPayloadPrefixes as $allowedPrefix) {
                    if (str_starts_with($relative, $allowedPrefix)) {
                        $registered = true;
                        break;
                    }
                }
                // 未声明位置的 migrations 交由 validateMigrations 给出精确错误码 PLUGIN_MIGRATIONS_FORBIDDEN
                if (!$registered && self::isMigrationsEntry($name)) {
                    continue;
                }
                if (!$registered) {
                    $problems[] = PackageText::message('archive_unregistered_entry', ['name' => $name]);
                }
                continue;
            }
            // 非标准兼容模式下允许旧版 admin-web/ 顶层目录；D02 标准模式要求前端位于 plugin/<app>/plugin-web/<app>/
            if (!$strictRelease && str_starts_with($name, 'admin-web/')) {
                continue;
            }
            if (!str_contains($name, '/') && in_array(strtolower($name), self::ALLOWED_ROOT_FILES, true)) {
                continue;
            }
            // 未声明位置的 migrations 交由 validateMigrations 给出精确错误码 PLUGIN_MIGRATIONS_FORBIDDEN
            if (self::isMigrationsEntry($name)) {
                continue;
            }
            $problems[] = PackageText::message('archive_unregistered_entry', ['name' => $name]);
        }

        return $problems;
    }

    /**
     * D02 标准发行包结构门禁：检查必带根文件与 src/、contract/ 目录。
     *
     * @param list<string> $names
     * @return list<string>
     */
    private static function standardReleaseStructureProblems(\ZipArchive $zip, array $names, string $payloadPrefix): array
    {
        $problems = [];
        $nameSet = array_fill_keys($names, true);
        foreach (self::REQUIRED_RELEASE_ROOT_FILES as $requiredFile) {
            if (!isset($nameSet[$requiredFile])) {
                $problems[] = PackageText::message('archive_release_missing_root_file', ['file' => $requiredFile]);
            }
        }
        if (isset($nameSet['LICENSE'])) {
            $license = self::readEntryBounded($zip, 'LICENSE', self::MANIFEST_MAX_BYTES);
            if ($license === null || trim($license) === '') {
                $problems[] = PackageText::message('archive_release_empty_license');
            }
        }

        $hasSrc = false;
        $hasContract = false;
        foreach ($names as $name) {
            if (str_starts_with($name, $payloadPrefix . 'src/') && !str_ends_with($name, '/')) {
                $hasSrc = true;
            }
            if ($name === $payloadPrefix . 'contract/openapi.yaml') {
                $hasContract = true;
            }
        }
        if (!$hasSrc) {
            $problems[] = PackageText::message('archive_release_missing_src', ['payload' => $payloadPrefix]);
        }
        if (!$hasContract) {
            $problems[] = PackageText::message('archive_release_missing_contract', ['payload' => $payloadPrefix]);
        }

        return $problems;
    }

    /**
     * 受控迁移白名单与内容校验：
     * - 任意未在 manifest.migrations.directories 登记的 migrations 目录段 -> PLUGIN_MIGRATIONS_FORBIDDEN；
     * - 已登记迁移目录必须含合法 schema-contract.json、至少一份正向 SQL，且不得夹带非迁移文件或越权 SQL。
     *
     * @param list<string> $names
     * @return array{problems: list<string>, error_code: ?string}
     */
    private static function validateMigrations(
        \ZipArchive $zip,
        array $names,
        string $payloadPrefix,
        PluginPackageManifest $manifest,
    ): array {
        $problems = [];
        $errorCode = null;
        $decl = $manifest->migrations;

        foreach ($names as $name) {
            if (!self::isMigrationsEntry($name)) {
                continue;
            }
            if ($decl === null) {
                $problems[] = PackageText::message('archive_migration_undeclared', ['name' => $name]);
                $errorCode = ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN;
                continue;
            }
            if (!str_starts_with($name, $payloadPrefix)) {
                $problems[] = PackageText::message('archive_migration_outside_payload', ['name' => $name]);
                $errorCode = ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN;
                continue;
            }
            $relative = substr($name, strlen($payloadPrefix));
            if (!$decl->coversRelativePath($relative)
                && !(str_ends_with($relative, '/') && $decl->coversContainerPath($relative))) {
                $problems[] = PackageText::message('archive_migration_unlisted_path', ['name' => $name]);
                $errorCode = ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN;
            }
        }

        if ($decl === null) {
            return ['problems' => $problems, 'error_code' => $errorCode];
        }

        $connectionTarget = self::migrationConnectionTargetProblems($zip, $payloadPrefix);
        if ($connectionTarget['problems'] !== []) {
            $problems = array_merge($problems, $connectionTarget['problems']);
            $errorCode ??= $connectionTarget['error_code'];
        }

        $declaredDirs = $decl->uniqueDirectories();
        $driverByDir = [];
        foreach ($decl->directories as $driver => $dir) {
            $driverByDir[$dir] ??= $driver;
        }
        foreach ($declaredDirs as $dir) {
            $dirPrefix = $payloadPrefix . $dir . '/';
            $rawContract = null;
            $upSqlCount = 0;
            /** @var array<string, string> $sqlFiles */
            $sqlFiles = [];

            foreach ($names as $name) {
                if (!str_starts_with($name, $dirPrefix) || str_ends_with($name, '/')) {
                    continue;
                }
                $sub = substr($name, strlen($dirPrefix));
                // 允许该目录直接存放或子目录存放另一个方言（若另一个方言也已在 directories 中声明）
                if (str_contains($sub, '/')) {
                    $nestedCovered = false;
                    foreach ($declaredDirs as $otherDir) {
                        if ($otherDir !== $dir && str_starts_with($otherDir, $dir . '/')
                            && str_starts_with($name, $payloadPrefix . $otherDir . '/')) {
                            $nestedCovered = true;
                            break;
                        }
                    }
                    if (!$nestedCovered) {
                        $problems[] = PackageText::message('archive_migration_unlisted_subpath', ['name' => $name]);
                        $errorCode ??= ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID;
                    }
                    continue;
                }

                if ($sub === 'schema-contract.json') {
                    $rawContract = self::readEntryBounded($zip, $name, self::INSPECTION_FILE_MAX_BYTES);
                    if ($rawContract === null) {
                        $problems[] = PackageText::message('archive_migration_schema_invalid', ['name' => $name]);
                        $errorCode ??= ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID;
                    }
                    continue;
                }

                if (preg_match('/^\d{4}_[a-z0-9_]+(\.down)?\.sql$/', $sub) !== 1) {
                    $problems[] = PackageText::message('archive_migration_nonstandard_file', ['name' => $name]);
                    $errorCode ??= ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID;
                    continue;
                }

                if (!str_ends_with($sub, '.down.sql')) {
                    $upSqlCount++;
                }

                $sql = self::readEntryBounded($zip, $name, self::INSPECTION_FILE_MAX_BYTES);
                if ($sql === null) {
                    $problems[] = PackageText::message('archive_migration_file_unreadable', ['name' => $name]);
                    $errorCode ??= ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID;
                    continue;
                }
                $sqlFiles[$sub] = $sql;
            }

            if ($rawContract === null) {
                $problems[] = PackageText::message('archive_migration_schema_missing', ['dir' => $dirPrefix]);
                $errorCode ??= ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID;
            }
            if ($upSqlCount === 0) {
                $problems[] = PackageText::message('archive_migration_sql_missing', ['dir' => $dirPrefix]);
                $errorCode ??= ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID;
            }

            $ownedObjects = [];
            if ($rawContract !== null) {
                $driver = $driverByDir[$dir] ?? 'pgsql';
                $contract = self::validateMigrationSchemaContract($rawContract, $driver, $manifest, $sqlFiles, $dirPrefix);
                if ($contract['problems'] !== []) {
                    $problems = array_merge($problems, $contract['problems']);
                    $errorCode ??= ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID;
                } else {
                    $ownedObjects = $contract['ownership'];
                }
            }
            if ($ownedObjects !== []) {
                $driver = $driverByDir[$dir] ?? 'pgsql';
                foreach ($sqlFiles as $sub => $sql) {
                    try {
                        PackageMigrationSql::assertAllowed($sql, $manifest->app, $driver, $ownedObjects);
                    } catch (\RuntimeException $error) {
                        $problems[] = PackageText::message('archive_migration_sql_rejected', [
                            'name' => $dirPrefix . $sub,
                            'detail' => $error->getMessage(),
                        ]);
                        $errorCode ??= ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION;
                    }
                }
            }
        }

        return ['problems' => $problems, 'error_code' => $errorCode];
    }

    /**
     * 命名连接的迁移目标映射契约尚未落地；声明了独立连接却携带迁移时 fail-closed，
     * 不把 SQL 猜落到宿主连接。
     *
     * @return array{problems: list<string>, error_code: ?string}
     */
    private static function migrationConnectionTargetProblems(\ZipArchive $zip, string $payloadPrefix): array
    {
        $contractEntry = $payloadPrefix . 'contract/openapi.yaml';
        if ($zip->locateName($contractEntry) === false) {
            return ['problems' => [], 'error_code' => null];
        }
        $raw = self::readEntryBounded($zip, $contractEntry, self::INSPECTION_FILE_MAX_BYTES);
        if ($raw === null) {
            return [
                'problems' => [PackageText::message('archive_migration_contract_unreadable', ['name' => $contractEntry])],
                'error_code' => ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID,
            ];
        }
        try {
            $decoded = Yaml::parse($raw);
        } catch (\Throwable) {
            $decoded = null;
        }
        if (!is_array($decoded) || array_is_list($decoded)) {
            return [
                'problems' => [PackageText::message('archive_migration_contract_unreadable', ['name' => $contractEntry])],
                'error_code' => ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID,
            ];
        }
        $connections = $decoded['x-connections'] ?? null;
        if ($connections === null || $connections === []) {
            return ['problems' => [], 'error_code' => null];
        }

        return [
            'problems' => [PackageText::message('archive_migration_named_connection_unresolved')],
            'error_code' => ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN,
        ];
    }

    /**
     * 核验一组已脱离 zip 的迁移材料：结构清单、SQL 摘要/steps 与对象归属必须
     * 重新成立。恢复前调用，不能只信运行目录当前内容。
     *
     * @param array<string, string> $sqlFiles 迁移目录直属 SQL 文件：文件名 => 内容
     * @return list<string>
     */
    public static function validateMigrationMaterial(
        string $rawContract,
        string $driver,
        PluginPackageManifest $manifest,
        array $sqlFiles,
        string $dirPrefix,
    ): array {
        $contract = self::validateMigrationSchemaContract($rawContract, $driver, $manifest, $sqlFiles, $dirPrefix);
        $problems = $contract['problems'];
        if ($contract['ownership'] !== []) {
            foreach ($sqlFiles as $sub => $sql) {
                try {
                    PackageMigrationSql::assertAllowed($sql, $manifest->app, $driver, $contract['ownership']);
                } catch (\RuntimeException $error) {
                    $problems[] = PackageText::message('archive_migration_sql_rejected', [
                        'name' => $dirPrefix . $sub,
                        'detail' => $error->getMessage(),
                    ]);
                }
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * 严格核验迁移结构清单，口径对齐 N02 MigrationSchema：
     * format_version/dialect/namespace、非空受管对象、每个迁移版本的 complete=true 期望结构、
     * up/down 文件名与 sha256、规范化 steps 摘要都必须与包内真实 SQL 一致。
     *
     * @param array<string, string> $sqlFiles 迁移目录直属 SQL 文件：文件名 => 内容
     * @return array{problems: list<string>, ownership: list<string>}
     */
    private static function validateMigrationSchemaContract(
        string $rawContract,
        string $driver,
        PluginPackageManifest $manifest,
        array $sqlFiles,
        string $dirPrefix,
    ): array {
        $problems = [];
        $decoded = json_decode($rawContract, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            return [
                'problems' => [PackageText::message('archive_migration_schema_invalid', ['name' => $dirPrefix . 'schema-contract.json'])],
                'ownership' => [],
            ];
        }
        $expectedDialect = $driver === 'mysql' ? 'mysql' : 'postgres';
        if (($decoded['format_version'] ?? null) !== 1
            || ($decoded['dialect'] ?? null) !== $expectedDialect
            || !isset($decoded['namespaces']) || !is_array($decoded['namespaces'])) {
            $problems[] = PackageText::message('archive_migration_contract_shape_invalid', ['name' => $dirPrefix . 'schema-contract.json']);
        }

        if ($manifest->migrations === null) {
            return [
                'problems' => [PackageText::message('archive_migration_contract_shape_invalid', ['name' => $dirPrefix . 'schema-contract.json'])],
                'ownership' => [],
            ];
        }
        $namespace = $manifest->migrations->namespace;
        $namespaces = isset($decoded['namespaces']) && is_array($decoded['namespaces']) ? $decoded['namespaces'] : [];
        $namespaceEntry = $namespaces[$namespace] ?? null;
        if (!is_array($namespaceEntry) || count($namespaces) !== 1) {
            $problems[] = PackageText::message('archive_migration_contract_namespace_invalid', [
                'namespace' => $namespace,
                'name' => $dirPrefix . 'schema-contract.json',
            ]);
            return ['problems' => $problems, 'ownership' => []];
        }

        $schemaName = $driver === 'mysql' ? 'mysql' : 'public';
        $prefix = PluginNamingGuard::expectedTablePrefix($manifest->app);
        $managedObjects = $namespaceEntry['managed_objects'] ?? null;
        $managedKeys = [];
        if (!is_array($managedObjects) || $managedObjects === []) {
            $problems[] = PackageText::message('archive_migration_contract_managed_missing', ['namespace' => $namespace]);
        } else {
            foreach ($managedObjects as $key) {
                if (!is_string($key) || preg_match('/^(table|sequence|index):([^.]+)\.([a-z_][a-z0-9_]*)$/', $key, $match) !== 1) {
                    $problems[] = PackageText::message('archive_migration_contract_object_invalid', ['key' => is_string($key) ? $key : '?']);
                    continue;
                }
                [$type, $objectSchema, $objectName] = [$match[1], $match[2], $match[3]];
                $inScope = $objectSchema === $schemaName
                    && (($type !== 'index' && PluginNamingGuard::allowsTableName($manifest->app, $objectName))
                        || ($type === 'index' && !str_contains($objectName, 'sand_system_') && str_contains($objectName, $prefix)));
                if (!$inScope) {
                    $problems[] = PackageText::message('archive_migration_contract_object_out_of_scope', ['key' => $key]);
                    continue;
                }
                $managedKeys[] = strtolower($key);
            }
        }

        $files = $namespaceEntry['files'] ?? null;
        $versions = $namespaceEntry['versions'] ?? null;
        if (!is_array($files) || $files === []) {
            $problems[] = PackageText::message('archive_migration_contract_files_missing', ['namespace' => $namespace]);
            $files = [];
        }
        if (!is_array($versions) || $versions === []) {
            $problems[] = PackageText::message('archive_migration_contract_versions_missing', ['namespace' => $namespace]);
            $versions = [];
        }

        foreach ($versions as $version => $versionEntry) {
            if (!is_string($version) || preg_match('/^\d{4}$/', $version) !== 1
                || !is_array($versionEntry)
                || ($versionEntry['complete'] ?? false) !== true
                || !isset($versionEntry['objects']) || !is_array($versionEntry['objects'])) {
                $problems[] = PackageText::message('archive_migration_contract_version_incomplete', ['version' => (string) $version]);
                continue;
            }
            foreach ($versionEntry['objects'] as $objectKey => $object) {
                $keyShapeOk = is_string($objectKey)
                    && preg_match('/^(table|sequence):([^.]+)\.([a-z_][a-z0-9_]*)$/', $objectKey, $objectMatch) === 1;
                if (!$keyShapeOk || !is_array($object)) {
                    $problems[] = PackageText::message('archive_migration_contract_version_incomplete', ['version' => $version]);
                    continue;
                }
                $objectTypeDeclared = $object['type'] ?? null;
                $columns = $object['columns'] ?? null;
                $constraints = $object['constraints'] ?? null;
                $indexes = $object['indexes'] ?? null;
                $triggers = $object['triggers'] ?? null;
                if ($objectTypeDeclared === 'table' && (
                    !is_array($columns) || !is_array($constraints) || !is_array($indexes) || !is_array($triggers)
                    || ($driver !== 'mysql' && (!is_string($object['relation_kind'] ?? null) || !is_string($object['persistence'] ?? null)))
                    || ($driver === 'mysql' && (!is_string($object['engine'] ?? null) || !is_string($object['collation'] ?? null)))
                )) {
                    $problems[] = PackageText::message('archive_migration_contract_version_incomplete', ['version' => $version]);
                    continue;
                }
                if ($objectTypeDeclared === 'sequence' && (
                    !is_string($object['increment'] ?? null) || !is_string($object['min'] ?? null)
                    || !is_string($object['max'] ?? null) || !is_string($object['start'] ?? null)
                    || !is_string($object['cache'] ?? null) || !is_bool($object['cycle'] ?? null)
                    || !array_key_exists('owned_by_table', $object) || !array_key_exists('owned_by_column', $object)
                    || ($object['owned_by_table'] !== null && !is_string($object['owned_by_table']))
                    || ($object['owned_by_column'] !== null && !is_string($object['owned_by_column']))
                )) {
                    $problems[] = PackageText::message('archive_migration_contract_version_incomplete', ['version' => $version]);
                    continue;
                }
                if ($objectTypeDeclared !== 'table' && $objectTypeDeclared !== 'sequence') {
                    $problems[] = PackageText::message('archive_migration_contract_version_incomplete', ['version' => $version]);
                    continue;
                }
                $objectType = $objectMatch[1];
                $objectSchema = $objectMatch[2];
                $objectName = $objectMatch[3];
                if ($objectTypeDeclared !== $objectType) {
                    $problems[] = PackageText::message('archive_migration_contract_version_incomplete', ['version' => $version]);
                    continue;
                }
                if ($objectSchema !== $schemaName || !PluginNamingGuard::allowsTableName($manifest->app, $objectName)) {
                    $problems[] = PackageText::message('archive_migration_contract_object_out_of_scope', ['key' => $objectKey]);
                }
                if ($objectType === 'sequence') {
                    $ownedByTable = $object['owned_by_table'] ?? null;
                    if (is_string($ownedByTable) && !PluginNamingGuard::allowsTableName($manifest->app, $ownedByTable)) {
                        $problems[] = PackageText::message('archive_migration_contract_object_out_of_scope', ['key' => $objectKey]);
                    }
                    continue;
                }
                if (!is_array($indexes)) {
                    $problems[] = PackageText::message('archive_migration_contract_version_incomplete', ['version' => $version]);
                    continue;
                }
                foreach (array_keys($indexes) as $indexName) {
                    $indexLower = is_string($indexName) ? strtolower($indexName) : '';
                    if ($indexLower === '' || preg_match('/^[a-z_][a-z0-9_]*$/', $indexLower) !== 1) {
                        $problems[] = PackageText::message('archive_migration_contract_version_incomplete', ['version' => $version]);
                        continue;
                    }
                    if (str_contains($indexLower, 'sand_system_')
                        || ($indexLower !== 'primary' && !str_contains($indexLower, $prefix))) {
                        $problems[] = PackageText::message('archive_migration_contract_object_out_of_scope', [
                            'key' => 'index:' . $objectSchema . '.' . $indexName,
                        ]);
                    }
                }
            }
        }

        $registeredFiles = [];
        foreach ($sqlFiles as $fileName => $sql) {
            $version = substr($fileName, 0, 4);
            $direction = str_ends_with($fileName, '.down.sql') ? 'down' : 'up';
            $versionEntry = $versions[$version] ?? null;
            if (!is_array($versionEntry) || ($versionEntry['complete'] ?? false) !== true || !is_array($versionEntry['objects'] ?? null)) {
                $problems[] = PackageText::message('archive_migration_contract_version_incomplete', ['version' => $version]);
                continue;
            }
            $entry = is_array($files[$version] ?? null) ? $files[$version] : null;
            $fileEntry = is_array($entry) && is_array($entry[$direction] ?? null) ? $entry[$direction] : null;
            $matches = is_array($fileEntry)
                && ($fileEntry['name'] ?? null) === $fileName
                && ($fileEntry['sha256'] ?? null) === hash('sha256', $sql);
            if (!$matches) {
                $problems[] = PackageText::message('archive_migration_contract_file_mismatch', ['file' => $dirPrefix . $fileName]);
                continue;
            }
            try {
                $expectedSteps = PackageMigrationSql::steps($sql);
            } catch (\RuntimeException) {
                $expectedSteps = null;
            }
            $actualSteps = self::normalizeContractSteps($fileEntry['steps'] ?? null);
            if ($expectedSteps === null || $actualSteps !== $expectedSteps) {
                $problems[] = PackageText::message('archive_migration_contract_steps_mismatch', ['file' => $dirPrefix . $fileName]);
                continue;
            }
            $registeredFiles[$fileName] = true;
        }

        foreach ($files as $version => $entry) {
            if (!is_string($version) || preg_match('/^\d{4}$/', $version) !== 1 || !is_array($entry)) {
                $problems[] = PackageText::message('archive_migration_contract_file_entry_invalid', ['version' => (string) $version]);
                continue;
            }
            foreach (['up', 'down'] as $direction) {
                $fileEntry = $entry[$direction] ?? null;
                if ($fileEntry === null) {
                    continue;
                }
                if (!is_array($fileEntry) || !is_string($fileEntry['name'] ?? null) || !isset($registeredFiles[$fileEntry['name']])) {
                    $problems[] = PackageText::message('archive_migration_contract_file_entry_invalid', ['version' => $version]);
                    continue;
                }
                if ($direction === 'down') {
                    $downTerminal = $namespaceEntry['down_terminal'] ?? null;
                    $expectedPrevious = str_pad((string) ((int) $version - 1), 4, '0', STR_PAD_LEFT);
                    if (!is_array($downTerminal) || ($downTerminal[$version] ?? null) !== $expectedPrevious) {
                        $problems[] = PackageText::message('archive_migration_contract_down_terminal_invalid', ['version' => $version]);
                    }
                }
            }
        }

        $ownership = array_values(array_unique($managedKeys));
        foreach ($versions as $versionEntry) {
            if (!is_array($versionEntry) || !is_array($versionEntry['objects'] ?? null)) {
                continue;
            }
            foreach ($versionEntry['objects'] as $objectKey => $object) {
                if (!is_string($objectKey) || !str_starts_with($objectKey, 'table:') || !is_array($object)) {
                    continue;
                }
                $schemaPart = substr($objectKey, strlen('table:'));
                $schemaDot = strrpos($schemaPart, '.');
                $objectSchema = $schemaDot === false ? $schemaPart : substr($schemaPart, 0, $schemaDot);
                $indexes = $object['indexes'] ?? null;
                if (!is_array($indexes)) {
                    continue;
                }
                foreach (array_keys($indexes) as $indexName) {
                    if (is_string($indexName) && preg_match('/^[a-z_][a-z0-9_]*$/', strtolower($indexName)) === 1) {
                        $ownership[] = 'index:' . strtolower($objectSchema) . '.' . strtolower($indexName);
                    }
                }
            }
        }

        return ['problems' => array_values(array_unique($problems)), 'ownership' => array_values(array_unique($ownership))];
    }

    /**
     * 把 JSON 里的 steps 归一成固定键序，避免 JSON 生成器按字母排序造成假性不符。
     *
     * @return list<array{seq: int, kind: string, sha256: string}>|null
     */
    private static function normalizeContractSteps(mixed $rawSteps): ?array
    {
        if (!is_array($rawSteps) || !array_is_list($rawSteps)) {
            return null;
        }
        $steps = [];
        foreach ($rawSteps as $index => $step) {
            if (!is_array($step)
                || ($step['seq'] ?? null) !== $index + 1
                || !is_string($step['kind'] ?? null)
                || !is_string($step['sha256'] ?? null)) {
                return null;
            }
            $steps[] = [
                'seq' => $index + 1,
                'kind' => $step['kind'],
                'sha256' => $step['sha256'],
            ];
        }

        return $steps;
    }

    /**
     * 校验包内 composer.lock 与 sbom.cdx.json（存在即验；标准发行模式强制必带）。
     *
     * @param list<string> $names
     * @return list<string>
     */
    private static function validateSupplyChainFiles(\ZipArchive $zip, array $names, bool $strictRelease): array
    {
        $problems = [];
        $nameSet = array_fill_keys($names, true);

        if (isset($nameSet['composer.lock'])) {
            $rawLock = self::readEntryBounded($zip, 'composer.lock', self::SUPPLY_CHAIN_MAX_BYTES);
            if ($rawLock === null) {
                $problems[] = PackageText::message('archive_lock_unreadable');
            } else {
                $lock = PackageSupplyChain::validateComposerLock($rawLock);
                if (!$lock['ok']) {
                    $problems = array_merge($problems, $lock['problems']);
                }
            }
        } elseif ($strictRelease) {
            $problems[] = PackageText::message('archive_lock_missing');
        }

        if (isset($nameSet['sbom.cdx.json'])) {
            $rawSbom = self::readEntryBounded($zip, 'sbom.cdx.json', self::SUPPLY_CHAIN_MAX_BYTES);
            if ($rawSbom === null) {
                $problems[] = PackageText::message('archive_sbom_unreadable');
            } else {
                $sbom = PackageSupplyChain::validateSbom($rawSbom);
                if (!$sbom['ok']) {
                    $problems = array_merge($problems, $sbom['problems']);
                }
            }
        } elseif ($strictRelease) {
            $problems[] = PackageText::message('archive_sbom_missing');
        }

        return $problems;
    }

    /**
     * 扫描载荷内 PHP 文件的 namespace 声明：
     * - 任何位置禁止命中保留命名空间（Sandadmin\、Webman\、Workerman\、support\、app\ 等）；
     * - 若 manifest 声明了 namespace，src/ 目录下的 PHP 文件必须落在该命名空间前缀下。
     *
     * @param list<string> $names
     * @return array{problems: list<string>, error_code: ?string}
     */
    private static function validatePhpNamespaces(
        \ZipArchive $zip,
        array $names,
        string $payloadPrefix,
        PluginPackageManifest $manifest,
    ): array {
        $problems = [];
        $errorCode = null;
        $expectedPrefix = $manifest->phpNamespace !== null ? rtrim($manifest->phpNamespace, '\\') : null;
        $srcPrefix = $payloadPrefix . ($manifest->sourceDir ?? 'src') . '/';

        foreach ($names as $name) {
            if (!str_starts_with($name, $payloadPrefix) || !str_ends_with(strtolower($name), '.php')) {
                continue;
            }
            $source = self::readEntryBounded($zip, $name, self::INSPECTION_FILE_MAX_BYTES);
            if ($source === null) {
                $problems[] = PackageText::message('archive_php_unreadable', ['name' => $name]);
                $errorCode ??= ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID;
                continue;
            }
            if (preg_match('/^\s*namespace\s+([A-Za-z_][A-Za-z0-9_\\\\]*)\s*[;{]/m', $source, $matches) !== 1) {
                continue;
            }
            $declaredNs = trim($matches[1], '\\');
            $nsCheck = PluginNamingGuard::validatePhpNamespace($declaredNs, $manifest->app);
            if (!$nsCheck['ok'] && $nsCheck['problem'] !== null) {
                $problems[] = PackageText::message('archive_ns_with_file', [
                    'problem' => $nsCheck['problem'],
                    'name' => $name,
                ]);
                $errorCode ??= $nsCheck['error_code'];
                continue;
            }
            if ($expectedPrefix !== null && str_starts_with($name, $srcPrefix)) {
                if ($declaredNs !== $expectedPrefix && !str_starts_with($declaredNs, $expectedPrefix . '\\')) {
                    $problems[] = PackageText::message('archive_ns_out_of_scope', [
                        'expected' => $expectedPrefix,
                        'actual' => $declaredNs,
                        'name' => $name,
                    ]);
                    $errorCode ??= ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION;
                }
            }
        }

        return ['problems' => $problems, 'error_code' => $errorCode];
    }

    /** 条目路径是否含 migrations 目录段（目录项自身也算；大小写归一）。 */
    private static function isMigrationsEntry(string $name): bool
    {
        try {
            $segments = SafeFs::normalizeSegments($name);
        } catch (SafeFsException) {
            return false;
        }
        foreach ($segments as $segment) {
            if (strtolower($segment) === 'migrations') {
                return true;
            }
        }

        return false;
    }

    /**
     * 逐条流式写出：不整读入内存，按实际解压字节执法。
     * zip 中央目录的 uncompressed size 可以被伪造，因此：
     * - 总大小上限不靠声明值预估，而把剩余额度传给 SafeFs 作实际字节硬切断；
     * - 压缩比按累计实际解压字节对照 zip 文件真实字节数递增复核；
     * - 单条写完复核声明尺寸与实际字节，不一致按异常包拒绝。
     * 返回累计后的总字节数。
     */
    private static function writeEntryStreamed(
        \ZipArchive $zip,
        int $index,
        string $name,
        SafeFs $safe,
        string $relative,
        int $totalBytes,
        int $maxTotalBytes,
        int $zipFileBytes,
        float $maxRatio,
    ): int {
        $source = $zip->getStreamIndex($index);
        if ($source === false) {
            throw new \RuntimeException('无法读取 zip 条目：' . $name);
        }
        try {
            $stat = $zip->statIndex($index);
            $declared = is_array($stat) ? $stat['size'] : 0;
            $remaining = $maxTotalBytes - $totalBytes;
            if ($declared > $remaining) {
                throw new \RuntimeException('解压总大小超过上限 ' . $maxTotalBytes . ' 字节（流式计数中止）');
            }
            try {
                $written = $safe->writeStream($relative, $source, 0644, $remaining);
            } catch (SafeFsException $error) {
                if ($error->reason === SafeFsException::SIZE_EXCEEDED) {
                    throw new \RuntimeException(
                        '解压总大小超过上限 ' . $maxTotalBytes . ' 字节（按实际解压字节硬切断）',
                        0,
                        $error,
                    );
                }

                throw $error;
            }
        } finally {
            fclose($source);
        }
        $totalBytes += $written;
        self::assertAmplificationWithin($totalBytes, $zipFileBytes, $maxRatio);
        if ($written !== $declared) {
            throw new \RuntimeException(
                'zip 条目声明尺寸 ' . $declared . ' 与实际解压 ' . $written . ' 字节不符：' . $name,
            );
        }

        return $totalBytes;
    }

    /**
     * 压缩比递增复核，口径 archive amplification：实际解出总字节 / zip 文件真实字节数。
     * 分母取自 filesize，不信 zip 头部任何尺寸字段；padding 真实增大输入文件
     * 体积时按同口径稀释，这是明确口径而非漏洞——膨胀的输入本身有传输/存储成本。
     */
    private static function assertAmplificationWithin(int $totalBytes, int $zipFileBytes, float $maxRatio): void
    {
        if ($totalBytes > 0 && $totalBytes / $zipFileBytes > $maxRatio) {
            throw new \RuntimeException(
                '压缩比 ' . round($totalBytes / $zipFileBytes, 1)
                . ' 超过上限 ' . $maxRatio . '（archive amplification：实际解出字节 / zip 文件真实字节）',
            );
        }
    }

    /**
     * 读取单个 zip 条目为字符串，按上限流式截停：超限或不存在返回 null。
     * 只用于有界小文件（manifest.json、供应链文件、迁移脚本等），载荷解包一律走 writeEntryStreamed。
     */
    private static function readEntryBounded(\ZipArchive $zip, string $name, int $maxBytes): ?string
    {
        $source = $zip->getStream($name);
        if ($source === false) {
            return null;
        }
        $content = '';
        try {
            while (!feof($source)) {
                $chunk = fread($source, 8192);
                if ($chunk === false) {
                    return null;
                }
                if ($chunk === '') {
                    break;
                }
                $content .= $chunk;
                if (strlen($content) > $maxBytes) {
                    return null;
                }
            }
        } finally {
            fclose($source);
        }

        return $content;
    }

    /** 解包失败回收目标目录；回收失败并进原异常消息上报，不吞掉。 */
    private static function discardTree(string $targetDir, \Throwable $cause): never
    {
        $note = '';
        if (is_dir($targetDir)) {
            try {
                SafeFs::removeTreeGuarded($targetDir, [dirname($targetDir)]);
            } catch (\Throwable $cleanup) {
                $note = '；已写内容回收失败需人工清理 ' . $targetDir . '：' . $cleanup->getMessage();
            }
        }

        throw new \RuntimeException($cause->getMessage() . $note, 0, $cause);
    }
}
