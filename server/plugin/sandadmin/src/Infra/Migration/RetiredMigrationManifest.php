<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

/**
 * D01 可信退役清单：host/0015–0040 原始 AI 迁移的唯一权威 checksum 登记。
 * 清单缺失、结构不符、文件名越界或 hash 非法都视为损坏，调用方必须 fail-closed。
 */
final readonly class RetiredMigrationManifest
{
    public const FILE_NAME = 'retired-host-migrations.json';

    /** @param list<RetiredVersionRange> $ranges */
    private function __construct(private array $ranges)
    {
    }

    /** @return list<RetiredVersionRange> */
    public function ranges(): array
    {
        return $this->ranges;
    }

    public static function pathForDirectory(string $migrationDirectory): ?string
    {
        $direct = rtrim($migrationDirectory, '/') . '/' . self::FILE_NAME;
        if (is_file($direct)) {
            return $direct;
        }
        $parent = dirname(rtrim($migrationDirectory, '/')) . '/' . self::FILE_NAME;
        if (is_file($parent)) {
            return $parent;
        }

        return null;
    }

    /** 目录是否进入 D01 续编形态：出现 0041+ 宿主迁移时必须提供可信退役清单。 */
    public static function directoryNeedsManifest(string $migrationDirectory): bool
    {
        if (self::pathForDirectory($migrationDirectory) !== null) {
            return true;
        }
        foreach (glob(rtrim($migrationDirectory, '/') . '/*.sql') ?: [] as $path) {
            $name = basename($path);
            if (preg_match('/^(\d{4})_[a-z0-9_]+(?:\.down)?\.sql$/', $name, $match) !== 1) {
                continue;
            }
            if ((int) $match[1] > RetiredVersionRange::HOST_AI_SPLIT_TO) {
                return true;
            }
        }

        return false;
    }

    public static function loadForDirectory(string $migrationDirectory, MigrationDialect $dialect): self
    {
        $path = self::pathForDirectory($migrationDirectory);
        if ($path === null) {
            throw new \InvalidArgumentException('D01 可信退役清单缺失：' . self::FILE_NAME);
        }
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw new \InvalidArgumentException('D01 可信退役清单不可读');
        }
        try {
            $document = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new \InvalidArgumentException('D01 可信退役清单 JSON 损坏', 0, $error);
        }
        if (!is_array($document)
            || ($document['schema_version'] ?? null) !== 1
            || ($document['decision'] ?? null) !== 'D01'
            || ($document['namespace'] ?? null) !== 'host') {
            throw new \InvalidArgumentException('D01 可信退役清单头部或 namespace 不符');
        }
        $rangeEntries = $document['retired_ranges'] ?? null;
        $frozenByDialect = $document['frozen_files'] ?? null;
        if (!is_array($rangeEntries) || count($rangeEntries) !== 1 || !is_array($frozenByDialect)) {
            throw new \InvalidArgumentException('D01 可信退役清单必须且只能登记一个退役区间与冻结文件表');
        }
        $rangeBounds = [];
        foreach ($rangeEntries as $entry) {
            if (!is_array($entry)
                || !is_string($entry['from'] ?? null)
                || !is_string($entry['to'] ?? null)
                || preg_match('/^\d{4}$/', $entry['from']) !== 1
                || preg_match('/^\d{4}$/', $entry['to']) !== 1) {
                throw new \InvalidArgumentException('D01 可信退役清单的退役区间格式非法');
            }
            if ((int) $entry['from'] !== RetiredVersionRange::HOST_AI_SPLIT_FROM
                || (int) $entry['to'] !== RetiredVersionRange::HOST_AI_SPLIT_TO
                || ($entry['next_host_version'] ?? null) !== '0041') {
                throw new \InvalidArgumentException('D01 可信退役清单的退役区间或续编版本不符合已审定边界');
            }
            $rangeBounds[] = [
                'from' => (int) $entry['from'],
                'to' => (int) $entry['to'],
                'reason' => is_string($entry['reason'] ?? null) ? $entry['reason'] : '',
            ];
        }
        $frozenMaps = [];
        foreach (['pgsql', 'mysql'] as $frozenDialect) {
            $frozenMaps[$frozenDialect] = self::validatedFrozenFiles(
                $frozenByDialect[$frozenDialect] ?? null,
                $frozenDialect,
                $rangeBounds,
            );
        }

        $dialectKey = $dialect === MigrationDialect::Postgres ? 'pgsql' : 'mysql';
        $ranges = [];
        foreach ($rangeBounds as $bound) {
            $ranges[] = new RetiredVersionRange(
                $bound['from'],
                $bound['to'],
                $bound['reason'],
                $frozenMaps[$dialectKey],
            );
        }

        return new self($ranges);
    }

    /**
     * 校验冻结文件表本身完整：退役区间内每个版本都必须同时登记 up/down 原始文件。
     *
     * @param list<array{from: int, to: int, reason: string}> $rangeBounds
     * @return array<string, string>
     */
    private static function validatedFrozenFiles(mixed $frozen, string $dialectKey, array $rangeBounds): array
    {
        if (!is_array($frozen) || $frozen === []) {
            throw new \InvalidArgumentException("D01 可信退役清单缺少 {$dialectKey} 冻结文件表");
        }
        $normalized = [];
        $upVersions = [];
        $downVersions = [];
        foreach ($frozen as $name => $hash) {
            if (!is_string($name) || !is_string($hash) || preg_match('/^[a-f0-9]{64}$/', $hash) !== 1) {
                throw new \InvalidArgumentException('D01 可信退役清单存在非法文件名或 checksum');
            }
            if (preg_match('/^(\d{4})_[a-z0-9_]+(?:\.down)?\.sql$/', $name, $match) !== 1
                || !RetiredVersionRange::hostAiSplit()->contains((int) $match[1])) {
                throw new \InvalidArgumentException('D01 可信退役清单登记了退役区间外文件：' . $name);
            }
            $normalized[$name] = $hash;
            if (str_ends_with($name, '.down.sql')) {
                $downVersions[$match[1]] = true;
            } else {
                $upVersions[$match[1]] = true;
            }
        }
        foreach ($rangeBounds as $bound) {
            for ($version = $bound['from']; $version <= $bound['to']; ++$version) {
                $versionName = str_pad((string) $version, 4, '0', STR_PAD_LEFT);
                if (!isset($upVersions[$versionName], $downVersions[$versionName])) {
                    throw new \InvalidArgumentException(
                        "D01 可信退役清单 {$dialectKey} 冻结文件表不完整：{$versionName} 缺少 up/down 登记"
                    );
                }
            }
        }

        return $normalized;
    }
}
