<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Plugin\Ecosystem\SandPluginManifestValidator;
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
     * migrations 判定口径（迁移执行器未实现前的过渡闸）：zip 任一条目路径含
     * migrations 目录段即拒（不限 payload 子树，口径零歧义），manifest.json
     * 显式声明非空 migrations 字段同样拒（空数组视为未声明）。都在内存目录项
     * 扫描阶段命中，早于 extract 零副作用；命中时 error_code 固定为
     * PLUGIN_MIGRATIONS_FORBIDDEN，其余问题为 null。
     *
     * @param array{max_entries?: int, max_total_bytes?: int, max_ratio?: float} $limits
     *        测试用小上限；生产缺省走类常量
     *
     * @return array{manifest: ?PluginPackageManifest, sand_manifest: ?\Sandadmin\Domain\Plugin\Ecosystem\SandPluginManifest, payload: ?string, problems: list<string>, error_code: ?string}
     *         payload 是 zip 内插件目录前缀（plugin/<app>/ 或 server/）
     */
    public static function inspect(string $zipFile, ?string $expectedSha256, array $limits = []): array
    {
        $empty = ['manifest' => null, 'sand_manifest' => null, 'payload' => null, 'problems' => [], 'error_code' => null];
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
            return ['manifest' => null, 'sand_manifest' => null, 'payload' => null, 'problems' => array_merge($problems, ['安装包不是可读取的 zip 文件']), 'error_code' => null];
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

            return ['manifest' => null, 'sand_manifest' => null, 'payload' => null, 'problems' => array_merge($problems, ['无法测定安装包实际字节数']), 'error_code' => null];
        }
        foreach (self::limitProblems($zip, $limitArgs[0], $limitArgs[1], $limitArgs[2], $zipFileBytes) as $issue) {
            $problems[] = $issue;
        }
        if ($problems !== []) {
            $zip->close();

            return ['manifest' => null, 'sand_manifest' => null, 'payload' => null, 'problems' => $problems, 'error_code' => $errorCode];
        }

        $rawManifest = self::readEntryBounded($zip, 'manifest.json', self::MANIFEST_MAX_BYTES);
        if ($rawManifest === null) {
            $zip->close();

            return ['manifest' => null, 'sand_manifest' => null, 'payload' => null, 'problems' => ['zip 根缺少 manifest.json 或清单超过大小上限'], 'error_code' => null];
        }
        $parsed = PluginPackageManifest::parse($rawManifest);
        if ($parsed['manifest'] === null) {
            $zip->close();

            return ['manifest' => null, 'sand_manifest' => null, 'payload' => null, 'problems' => $parsed['problems'], 'error_code' => null];
        }
        $manifest = $parsed['manifest'];

        // manifest 显式声明 migrations 也是迁移内容：parse 不消费未知字段，这里单独看一眼
        $decodedManifest = json_decode($rawManifest, true);
        if (is_array($decodedManifest) && !empty($decodedManifest['migrations'])) {
            $problems[] = 'manifest.json 声明了 migrations 字段，迁移执行器未实现，暂不支持';
            $errorCode = ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN;
        }

        // sand-plugin.json 是 1.x 强清单；老包只有 manifest.json 时保持既有行为。
        // 只要新清单出现在包里，就必须过强 Schema，且与过渡清单的关键身份一致。
        $sandManifest = null;
        $sandPluginStat = $zip->statName('sand-plugin.json');
        if (is_array($sandPluginStat)) {
            $rawSandPlugin = self::readEntryBounded($zip, 'sand-plugin.json', self::MANIFEST_MAX_BYTES);
            if ($rawSandPlugin === null) {
                $problems[] = ErrorText::detail('sand_plugin_manifest_unreadable');
            } else {
                $sandParsed = SandPluginManifestValidator::parse($rawSandPlugin);
                if ($sandParsed['manifest'] === null) {
                    foreach ($sandParsed['problems'] as $problem) {
                        $problems[] = $problem;
                    }
                } else {
                    $sandManifest = $sandParsed['manifest'];
                    if ($sandManifest->app !== $manifest->app) {
                        $problems[] = ErrorText::detail('sand_plugin_identity_mismatch');
                    }
                    if ($sandManifest->version !== $manifest->version) {
                        $problems[] = ErrorText::detail('sand_plugin_version_mismatch');
                    }
                    $sandDatabases = $sandManifest->databases;
                    $legacyDatabases = $manifest->databases;
                    sort($sandDatabases);
                    sort($legacyDatabases);
                    if ($sandDatabases !== $legacyDatabases) {
                        $problems[] = ErrorText::detail('sand_plugin_database_mismatch');
                    }
                    $sandRequires = array_keys($sandManifest->requires);
                    $legacyRequires = array_keys($manifest->requires);
                    sort($sandRequires);
                    sort($legacyRequires);
                    if ($sandRequires !== $legacyRequires) {
                        $problems[] = ErrorText::detail('sand_plugin_dependencies_mismatch');
                    }
                }
            }
        }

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
        if ($payload !== null) {
            foreach ($names as $name) {
                if (self::isPayloadManifestEntry($name, $payload)) {
                    $problems[] = ErrorText::detail('sand_plugin_manifest_root_only_prefix') . $name;
                }
            }
        }
        $zip->close();

        if ($problems !== []) {
            return ['manifest' => null, 'sand_manifest' => null, 'payload' => null, 'problems' => $problems, 'error_code' => $errorCode];
        }

        return ['manifest' => $manifest, 'sand_manifest' => $sandManifest, 'payload' => $payload, 'problems' => [], 'error_code' => null];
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
                if (self::isPayloadManifestEntry($name, $payloadPrefix)) {
                    throw new \RuntimeException(ErrorText::detail('sand_plugin_manifest_root_only_prefix') . $name);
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
                throw new \RuntimeException(ErrorText::detail('extracted_size_limit_exceeded_prefix') . $maxTotalBytes . ' 字节（根清单计入同一预算）');
            }
            // 根清单覆盖 payload 内同名文件，落位后的声明以 zip 根为准
            $safe->writeBytes('manifest.json', $rawManifest, 0644, $maxTotalBytes - $totalBytes);
            $totalBytes += $manifestBytes;
            self::assertAmplificationWithin($totalBytes, $zipFileBytes, $maxRatio);
            $manifestStat = $zip->statName('manifest.json');
            if (is_array($manifestStat) && $manifestStat['size'] !== $manifestBytes) {
                throw new \RuntimeException(
                    ErrorText::detail('zip_entry_declared_size_prefix') . $manifestStat['size'] . ErrorText::detail('actual_extracted_infix') . $manifestBytes . ' 字节不符：manifest.json',
                );
            }
            $sandPluginStat = $zip->statName('sand-plugin.json');
            if (is_array($sandPluginStat)) {
                $rawSandPlugin = self::readEntryBounded($zip, 'sand-plugin.json', self::MANIFEST_MAX_BYTES);
                if ($rawSandPlugin === null) {
                    throw new \RuntimeException(ErrorText::detail('sand_plugin_manifest_unreadable'));
                }
                $sandPluginBytes = strlen($rawSandPlugin);
                if ($totalBytes + $sandPluginBytes > $maxTotalBytes) {
                    throw new \RuntimeException(ErrorText::detail('extracted_size_limit_exceeded_prefix') . $maxTotalBytes . ErrorText::detail('bytes_manifest_budget_suffix'));
                }
                $safe->writeBytes('sand-plugin.json', $rawSandPlugin, 0644, $maxTotalBytes - $totalBytes);
                $totalBytes += $sandPluginBytes;
                self::assertAmplificationWithin($totalBytes, $zipFileBytes, $maxRatio);
                if ($sandPluginStat['size'] !== $sandPluginBytes) {
                    throw new \RuntimeException(
                        ErrorText::detail('zip_entry_declared_size_prefix') . $sandPluginStat['size'] . ErrorText::detail('actual_extracted_infix') . $sandPluginBytes . ErrorText::detail('bytes_mismatch_sand_plugin_suffix'),
                    );
                }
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

    /** 强清单权威来源固定为 zip 根；载荷内同路径一律视为混淆来源。 */
    private static function isPayloadManifestEntry(string $name, string $payloadPrefix): bool
    {
        try {
            $nameSegments = SafeFs::normalizeSegments($name);
            $payloadSegments = SafeFs::normalizeSegments($payloadPrefix);
        } catch (SafeFsException) {
            return false;
        }
        $prefix = strtolower(implode('/', $payloadSegments) . '/sand-plugin.json');
        $lowerName = strtolower(implode('/', $nameSegments));

        return $lowerName === $prefix || str_starts_with($lowerName, $prefix . '/');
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
            // migrations 段单独成条：拒因不是「禁带文件」而是「执行器未实现」，
            // inspect 据此回填 error_code，文案要让安装方看懂；名单比较大小写归一
            if (strtolower($segment) === 'migrations') {
                return 'zip 条目含 migrations 迁移目录，迁移执行器未实现，暂不支持：' . $name;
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
                throw new \RuntimeException(ErrorText::detail('extracted_size_limit_exceeded_prefix') . $maxTotalBytes . ' 字节（流式计数中止）');
            }
            try {
                $written = $safe->writeStream($relative, $source, 0644, $remaining);
            } catch (SafeFsException $error) {
                if ($error->reason === SafeFsException::SIZE_EXCEEDED) {
                    throw new \RuntimeException(
                        ErrorText::detail('extracted_size_limit_exceeded_prefix') . $maxTotalBytes . ' 字节（按实际解压字节硬切断）',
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
                ErrorText::detail('zip_entry_declared_size_prefix') . $declared . ErrorText::detail('actual_extracted_infix') . $written . ' 字节不符：' . $name,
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
