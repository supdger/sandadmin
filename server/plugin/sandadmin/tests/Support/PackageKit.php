<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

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
        $entries['manifest.json'] = $manifest;

        $zip = self::openZip($file);
        self::addTree($zip, self::fixtureDir($app), 'plugin/' . $app);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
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

    private static function openZip(string $file): \ZipArchive
    {
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('无法创建测试 zip：' . $file);
        }

        return $zip;
    }

    private static function addTree(\ZipArchive $zip, string $dir, string $prefix): void
    {
        $items = scandir($dir);
        if ($items === false) {
            throw new \RuntimeException('无法读取目录 ' . $dir);
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                self::addTree($zip, $path, $prefix . '/' . $item);
            } elseif (!$zip->addFile($path, $prefix . '/' . $item)) {
                throw new \RuntimeException('无法加入 zip 条目 ' . $item);
            }
        }
    }
}
