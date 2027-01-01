<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Infra\File\SafeFs;
use Sandadmin\Infra\File\SafeFsException;

/**
 * 发行 zip 的只读检查与解包。完整性只靠 sha256，不做验签。
 * 检查全在内存里读目录项，不 extractTo：条目逐个过白名单后
 * 才写到目标目录，zip slip 与禁带内容到不了文件系统。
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

    /** zip bomb 三条上限默认值；解压总大小按未压缩字节计。 */
    public const MAX_ENTRIES = 4096;
    public const MAX_TOTAL_BYTES = 536870912;
    public const MAX_RATIO = 100.0;

    /** manifest.json 是有界小文件，超过即按异常包拒绝。 */
    private const MANIFEST_MAX_BYTES = 1048576;

    /**
     * migrations 判定口径：manifest.json 必须先显式声明 migrations，
     * 迁移文件只能放在插件 database/migrations/ 契约目录内，且仅允许
     * 声明式 SQL 与 schema-contract.json；未声明却携带迁移文件同样拒绝。
     * 扫描阶段命中，早于 extract 零副作用；命中时 error_code 固定为
     * PLUGIN_MIGRATIONS_FORBIDDEN，其余问题为 null。
     *
     * @param array{max_entries?: int, max_total_bytes?: int, max_ratio?: float} $limits
     *        测试用小上限；生产缺省走类常量
     *
     * @return array{manifest: ?PluginPackageManifest, payload: ?string, problems: list<string>, error_code: ?string}
     *         payload 是 zip 内插件目录前缀（plugin/<app>/ 或 server/）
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

        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (!is_string($name) || $name === '') {
                continue;
            }
            $names[] = $name;
        }

        $errorCode = null;
        foreach ($names as $name) {
            $issue = self::entryProblem($name);
            if ($issue !== null) {
                $problems[] = $issue;
                if (self::isMigrationsEntry($name)) {
                    $errorCode = ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN;
                }
            }
        }
        $limitArgs = [
            $limits['max_entries'] ?? self::MAX_ENTRIES,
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

            return ['manifest' => null, 'payload' => null, 'problems' => $problems, 'error_code' => $errorCode];
        }

        $rawManifest = self::readEntryBounded($zip, 'manifest.json', self::MANIFEST_MAX_BYTES);
        if ($rawManifest === null) {
            $zip->close();

            return ['manifest' => null, 'payload' => null, 'problems' => ['zip 根缺少 manifest.json 或清单超过大小上限'], 'error_code' => null];
        }
        $parsed = PluginPackageManifest::parse($rawManifest);
        if ($parsed['manifest'] === null) {
            $zip->close();

            return ['manifest' => null, 'payload' => null, 'problems' => $parsed['problems'], 'error_code' => null];
        }
        $manifest = $parsed['manifest'];

        $decodedManifest = json_decode($rawManifest, true);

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
        if ($hasPluginTree && $hasServerTree) {
            $problems[] = '安装包同时携带 plugin/' . $manifest->app . '/ 与 server/ 两种载荷布局，无法判定';
        } elseif ($hasPluginTree) {
            $payload = 'plugin/' . $manifest->app . '/';
        } elseif ($hasServerTree) {
            $payload = 'server/';
        } else {
            $problems[] = '安装包缺少插件载荷：既无 plugin/' . $manifest->app . '/ 也无 server/ 子树';
        }
        $migrationSpec = is_array($decodedManifest) ? $decodedManifest['migrations'] ?? null : null;
        $migrationDeclared = $migrationSpec !== null && $migrationSpec !== [];
        $migrationRoots = [];
        if ($payload === 'plugin/' . $manifest->app . '/') {
            $migrationRoots[] = 'plugin/' . $manifest->app . '/database/migrations/';
        }
        if ($payload === 'server/') {
            $migrationRoots[] = 'server/plugin/' . $manifest->app . '/database/migrations/';
        }
        $hasMigrationEntries = false;
        foreach ($names as $name) {
            if (!self::isMigrationsEntry($name)) {
                continue;
            }
            if (!$migrationDeclared) {
                $problems[] = 'migration file requires manifest migrations declaration: ' . $name;
                $errorCode ??= ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID;
                continue;
            }
            $inside = false;
            foreach ($migrationRoots as $root) {
                if (str_starts_with($name, $root)) {
                    $inside = true;
                    break;
                }
            }
            if (!$inside) {
                $problems[] = 'migration file must stay inside declared database/migrations directory: ' . $name;
                $errorCode ??= ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID;
                continue;
            }
            if (!str_ends_with($name, '/')) {
                $hasMigrationEntries = true;
                $lower = strtolower($name);
                if (!str_ends_with($lower, '.sql') && !str_ends_with($lower, 'schema-contract.json')) {
                    $problems[] = 'migration directory allows only declarative SQL and schema-contract.json: ' . $name;
                    $errorCode ??= ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID;
                }
            }
        }
        if ($migrationDeclared && !$hasMigrationEntries) {
            $problems[] = 'manifest declares migrations but package has no migration file or schema-contract.json';
            $errorCode ??= ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID;
        }
        if ($migrationDeclared && $payload !== null) {
            foreach (self::migrationProblems($migrationSpec, $manifest, $names, $payload, $migrationRoots) as $issue) {
                $problems[] = $issue;
                $errorCode ??= ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID;
            }
        }
        $zip->close();

        if ($problems !== []) {
            return ['manifest' => null, 'payload' => null, 'problems' => $problems, 'error_code' => $errorCode];
        }

        return ['manifest' => $manifest, 'payload' => $payload, 'problems' => [], 'error_code' => null];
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
     */
    public static function unpack(
        string $zipFile,
        string $payloadPrefix,
        string $targetDir,
        PluginPackageManifest $manifest,
        array $limits = [],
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
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (!is_string($name)) {
                    continue;
                }
                if (!str_starts_with($name, $payloadPrefix)) {
                    continue;
                }
                if (self::entryProblem($name) !== null) {
                    throw new \RuntimeException('安装包含非法条目：' . $name);
                }
                $relative = substr($name, strlen($payloadPrefix));
                if ($relative === '') {
                    continue;
                }
                if (str_ends_with($name, '/')) {
                    $safe->makeDir($relative, 0755);
                    continue;
                }
                $totalBytes = self::writeEntryStreamed(
                    $zip,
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
            $problems[] = '条目数 ' . $zip->numFiles . ' 超过上限 ' . $maxEntries;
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

    /** 条目路径是否踩红线；返回问题描述或 null。名单比较大小写归一。 */
    private static function entryProblem(string $name): ?string
    {
        try {
            $segments = SafeFs::normalizeSegments($name);
        } catch (SafeFsException $error) {
            return 'zip 条目路径非法：' . $name . '（' . $error->getMessage() . '）';
        }
        $base = $segments[count($segments) - 1];
        $baseLower = strtolower($base);
        foreach ($segments as $segment) {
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

    /** 条目路径是否含 migrations 目录段（目录项自身也算；大小写归一）。 */
    /**
     * 声明写错时执行器会找不到目录；必须在安装前拒绝，不能当作没有迁移继续发布。
     *
     * @param list<string> $names
     * @param list<string> $roots
     * @return list<string>
     */
    private static function migrationProblems(mixed $spec, PluginPackageManifest $manifest, array $names, string $payload, array $roots): array
    {
        $directories = is_array($spec) ? $spec['directories'] ?? null : null;
        if (!is_array($directories) || array_is_list($directories)) {
            return ['manifest migrations must declare directories keyed by database'];
        }
        if (array_key_exists('namespace', $spec) && !is_string($spec['namespace'])) {
            return ['manifest migrations.namespace must be a string'];
        }
        $problems = [];
        $covered = [];
        foreach ($directories as $database => $directory) {
            $path = is_string($directory) ? $payload . $directory . '/' : '';
            $inside = array_filter($roots, static fn (string $root): bool => str_starts_with($path, $root)) !== [];
            if (!in_array($database, ['pgsql', 'mysql'], true) || !$inside || self::entryProblem($path . 'schema-contract.json') !== null) {
                $problems[] = 'manifest migrations.directories entry is invalid: ' . $database;
                continue;
            }
            $covered[$database] = $path;
        }
        foreach ($manifest->databases as $database) {
            $path = $covered[$database] ?? null;
            if ($path === null || !in_array($path . 'schema-contract.json', $names, true)) {
                $problems[] = 'manifest migrations directory or schema-contract.json is missing for ' . $database;
            }
        }
        foreach ($names as $name) {
            if (self::isMigrationsEntry($name) && !str_ends_with($name, '/')
                && !in_array(dirname($name) . '/', $covered, true)) {
                $problems[] = 'migration file is outside the declared directories: ' . $name;
            }
        }

        return $problems;
    }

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
        string $name,
        SafeFs $safe,
        string $relative,
        int $totalBytes,
        int $maxTotalBytes,
        int $zipFileBytes,
        float $maxRatio,
    ): int {
        $source = $zip->getStream($name);
        if ($source === false) {
            throw new \RuntimeException('无法读取 zip 条目：' . $name);
        }
        try {
            $stat = $zip->statName($name);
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
     * 只用于有界小文件（manifest.json），载荷条目一律走 writeEntryStreamed。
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
