<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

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
     * @param array{max_entries?: int, max_total_bytes?: int, max_ratio?: float} $limits
     *        测试用小上限；生产缺省走类常量
     *
     * @return array{manifest: ?PluginPackageManifest, payload: ?string, problems: list<string>}
     *         payload 是 zip 内插件目录前缀（plugin/<app>/ 或 server/）
     */
    public static function inspect(string $zipFile, ?string $expectedSha256, array $limits = []): array
    {
        $empty = ['manifest' => null, 'payload' => null, 'problems' => []];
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
            return ['manifest' => null, 'payload' => null, 'problems' => array_merge($problems, ['安装包不是可读取的 zip 文件'])];
        }

        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (!is_string($name) || $name === '') {
                continue;
            }
            $names[] = $name;
        }

        foreach ($names as $name) {
            $issue = self::entryProblem($name);
            if ($issue !== null) {
                $problems[] = $issue;
            }
        }
        $limitArgs = [
            $limits['max_entries'] ?? self::MAX_ENTRIES,
            $limits['max_total_bytes'] ?? self::MAX_TOTAL_BYTES,
            $limits['max_ratio'] ?? self::MAX_RATIO,
        ];
        foreach (self::limitProblems($zip, $limitArgs[0], $limitArgs[1], $limitArgs[2]) as $issue) {
            $problems[] = $issue;
        }
        if ($problems !== []) {
            $zip->close();

            return ['manifest' => null, 'payload' => null, 'problems' => $problems];
        }

        $rawManifest = self::readEntryBounded($zip, 'manifest.json', self::MANIFEST_MAX_BYTES);
        if ($rawManifest === null) {
            $zip->close();

            return ['manifest' => null, 'payload' => null, 'problems' => ['zip 根缺少 manifest.json 或清单超过大小上限']];
        }
        $parsed = PluginPackageManifest::parse($rawManifest);
        if ($parsed['manifest'] === null) {
            $zip->close();

            return ['manifest' => null, 'payload' => null, 'problems' => $parsed['problems']];
        }
        $manifest = $parsed['manifest'];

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
        $zip->close();

        if ($problems !== []) {
            return ['manifest' => null, 'payload' => null, 'problems' => $problems];
        }

        return ['manifest' => $manifest, 'payload' => $payload, 'problems' => []];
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
        $zip = new \ZipArchive();
        if ($zip->open($zipFile, \ZipArchive::RDONLY) !== true) {
            throw new \RuntimeException('无法打开安装包：' . $zipFile);
        }
        try {
            $limitProblems = self::limitProblems($zip, $maxEntries, $maxTotalBytes, $maxRatio);
            if ($limitProblems !== []) {
                throw new \RuntimeException('安装包超出解压上限：' . implode('；', $limitProblems));
            }
            $safe = SafeFs::open($targetDir, 0755);
            $compressedTotal = self::compressedBytesTotal($zip);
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
                    $compressedTotal,
                    $maxRatio,
                );
            }
            $rawManifest = self::readEntryBounded($zip, 'manifest.json', self::MANIFEST_MAX_BYTES);
            if ($rawManifest === null) {
                throw new \RuntimeException('zip 根缺少 manifest.json 或清单超过大小上限');
            }
            // 根清单覆盖 payload 内同名文件，落位后的声明以 zip 根为准
            $safe->writeBytes('manifest.json', $rawManifest, 0644);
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
     * 流式写出时另按实际字节硬卡总大小，声明说谎也写不超。
     *
     * @return list<string>
     */
    private static function limitProblems(\ZipArchive $zip, int $maxEntries, int $maxTotalBytes, float $maxRatio): array
    {
        $problems = [];
        if ($zip->numFiles > $maxEntries) {
            $problems[] = '条目数 ' . $zip->numFiles . ' 超过上限 ' . $maxEntries;
        }
        $totalSize = 0;
        $totalCompressed = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!is_array($stat)) {
                continue;
            }
            $size = $stat['size'];
            $compressed = $stat['comp_size'];
            $totalSize += $size;
            $totalCompressed += $compressed;
        }
        if ($totalSize > $maxTotalBytes) {
            $problems[] = '解压后总大小 ' . $totalSize . ' 字节超过上限 ' . $maxTotalBytes;
        }
        if ($totalSize > 0 && $totalCompressed === 0) {
            $problems[] = '压缩比异常：声明压缩尺寸为零';
        } elseif ($totalCompressed > 0 && $totalSize / $totalCompressed > $maxRatio) {
            $problems[] = '压缩比 ' . round($totalSize / $totalCompressed, 1) . ' 超过上限 ' . $maxRatio;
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

    /**
     * 逐条流式写出：不整读入内存，按实际解压字节执法。
     * zip 中央目录的 uncompressed size 可以被伪造，因此：
     * - 总大小上限不靠声明值预估，而把剩余额度传给 SafeFs 作实际字节硬切断；
     * - 压缩比按累计实际解压字节对照全包压缩尺寸递增复核；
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
        int $compressedTotal,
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
        // 分母用全包声明压缩尺寸：它决定 zip 数据布局，伪造它解压本身即失败
        if ($totalBytes > 0 && $compressedTotal === 0) {
            throw new \RuntimeException('压缩比异常：声明压缩尺寸为零而实际解压出字节');
        }
        if ($compressedTotal > 0 && $totalBytes / $compressedTotal > $maxRatio) {
            throw new \RuntimeException(
                '压缩比 ' . round($totalBytes / $compressedTotal, 1)
                . ' 超过上限 ' . $maxRatio . '（按实际解压字节递增复核）',
            );
        }
        if ($written !== $declared) {
            throw new \RuntimeException(
                'zip 条目声明尺寸 ' . $declared . ' 与实际解压 ' . $written . ' 字节不符：' . $name,
            );
        }

        return $totalBytes;
    }

    /** 全包条目压缩尺寸合计：压缩尺寸决定 zip 数据布局，作压缩比复核的分母。 */
    private static function compressedBytesTotal(\ZipArchive $zip): int
    {
        $compressedTotal = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (is_array($stat)) {
                $compressedTotal += $stat['comp_size'];
            }
        }

        return $compressedTotal;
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
