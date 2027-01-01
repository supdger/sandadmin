<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

/**
 * 半成品库检测：账本与迁移文件目录逐项核对，纯函数、可单测。
 * 共享账本里目录外命名空间（宿主或其他插件）只拦截 failed/非法状态；
 * 本目录覆盖的命名空间仍逐版本核对文件、checksum 与序列。
 * 违例即半成品库——执行器必须拒绝继续，并给出修复指引。
 */
final class LedgerConsistency
{
    /**
     * @param list<MigrationFile> $files 迁移文件（按命名空间、版本排序）
     * @param list<LedgerRow> $rows 账本全部行
     * @return list<string> 违例描述；空数组 = 一致
     */
    public static function problems(array $files, array $rows): array
    {
        $problems = [];
        $fileByKey = [];
        $filesByNs = [];
        $catalogNamespaces = [];
        foreach ($files as $file) {
            $fileByKey[$file->namespace . '' . $file->version] = $file;
            $filesByNs[$file->namespace][] = $file;
            $catalogNamespaces[$file->namespace] = true;
        }

        $rowsByNs = [];
        $recordedKeys = [];
        foreach ($rows as $row) {
            $rowsByNs[$row->namespace][] = $row;
            $key = $row->namespace . '' . $row->version;
            if (isset($recordedKeys[$key])) {
                $problems[] = "账本 {$row->namespace}/{$row->version} 存在多条同版本记录，无法判定当前状态";
            }
            $recordedKeys[$key] = true;
            $file = $fileByKey[$key] ?? null;
            if ($row->status === 'failed') {
                $problems[] = "账本存在 failed 记录 {$row->namespace}/{$row->version}"
                    . "（direction={$row->direction}）：上次执行中断，库结构可能停在半改状态";
            }
            if (!in_array($row->status, ['applied', 'failed', 'rolled_back'], true)) {
                $problems[] = "账本 {$row->namespace}/{$row->version} 的 status 非法：{$row->status}";
            }
            if ($file === null) {
                if (isset($catalogNamespaces[$row->namespace])) {
                    $problems[] = "账本 {$row->namespace}/{$row->version}"
                        . "（{$row->filename}）在迁移目录里找不到对应文件";
                }
                continue;
            }
            if ($row->status === 'applied'
                && $row->direction === 'up'
                && !hash_equals($file->checksum, $row->checksum)) {
                $problems[] = "已应用的迁移文件被改动：{$row->namespace}/{$row->version}"
                    . '（账本 checksum 与文件 sha256 不符）';
            }
            if ($row->status === 'rolled_back'
                && $row->direction === 'down'
                && $file->hasDown()
                && !hash_equals($file->downChecksum(), $row->checksum)) {
                $problems[] = "回退文件被改动：{$row->namespace}/{$row->version}"
                    . '（账本 checksum 与 .down.sql sha256 不符）';
            }
        }

        foreach ($filesByNs as $namespace => $namespaceFiles) {
            $applied = [];
            $recorded = [];
            foreach ($rowsByNs[$namespace] ?? [] as $row) {
                $recorded[] = $row->version;
                if ($row->status === 'applied') {
                    $applied[] = $row->version;
                }
            }
            sort($applied, SORT_STRING);
            sort($recorded, SORT_STRING);
            $version = static fn (MigrationFile $file): string => $file->version;
            $prefix = array_slice(
                array_map($version, MigrationRetirement::sequence($namespaceFiles, $applied)),
                0,
                count($applied),
            );
            if ($applied !== $prefix) {
                $problems[] = "命名空间 {$namespace} 账本与迁移序列对不上："
                    . 'applied=[' . implode(',', $applied) . ']，'
                    . '按文件序列应是前缀 [' . implode(',', $prefix) . ']';
            }
            if ($recorded !== []) {
                $boundary = $recorded[count($recorded) - 1];
                foreach (array_map($version, MigrationRetirement::sequence($namespaceFiles, $recorded)) as $expected) {
                    if ($expected <= $boundary && !in_array($expected, $recorded, true)) {
                        $problems[] = "命名空间 {$namespace} 的版本 {$expected}"
                            . '排在已记账版本之前却没有账本行（账本可能丢行）';
                    }
                }
            }
        }

        return $problems;
    }

    /**
     * 单命名空间隔离一致性核对（P0-01 + P0-09）：
     * 只核对指定命名空间的账本行与该命名空间的迁移文件，不因其他插件或已卸载插件的账本行阻断当前命名空间；
     * 若宿主存在退役编号区间（如 0015–0040）内的历史行，输出明确的历史接管诊断提示。
     *
     * @param list<MigrationFile> $files 该命名空间的迁移文件（按版本排序）
     * @param list<LedgerRow> $rows 账本全部行（内部按 $namespace 过滤）
     * @param list<RetiredVersionRange> $retiredRanges 仅宿主允许的退役编号区间
     * @return list<string> 违例描述；空数组 = 一致
     */
    public static function problemsForNamespace(
        string $namespace,
        array $files,
        array $rows,
        array $retiredRanges = [],
    ): array {
        $scopedFiles = array_values(array_filter(
            $files,
            static fn (MigrationFile $file): bool => $file->namespace === $namespace,
        ));
        $scopedRows = array_values(array_filter(
            $rows,
            static fn (LedgerRow $row): bool => $row->namespace === $namespace,
        ));
        if ($retiredRanges === []) {
            return self::problems($scopedFiles, $scopedRows);
        }

        $retiredDiagnostics = self::retiredHistoryDiagnostics($namespace, $scopedFiles, $scopedRows, $retiredRanges);
        $activeRows = array_values(array_filter(
            $scopedRows,
            static function (LedgerRow $row) use ($retiredRanges): bool {
                foreach ($retiredRanges as $range) {
                    if ($range->containsVersion($row->version)) {
                        return false;
                    }
                }

                return true;
            },
        ));

        return array_merge($retiredDiagnostics, self::problems($scopedFiles, $activeRows));
    }

    /**
     * 退役历史既核验现存行身份，也核验区间内外的连续性。
     *
     * @param list<MigrationFile> $files
     * @param list<LedgerRow> $rows
     * @param list<RetiredVersionRange> $retiredRanges
     * @return list<string>
     */
    public static function retiredHistoryDiagnostics(string $namespace, array $files, array $rows, array $retiredRanges): array
    {
        $scopedRows = array_values(array_filter(
            $rows,
            static fn (LedgerRow $row): bool => $row->namespace === $namespace,
        ));
        $diagnostics = self::retiredLedgerDiagnostics($namespace, $scopedRows, $retiredRanges);
        if ($diagnostics !== []) {
            return $diagnostics;
        }

        return self::retiredGaps($namespace, $files, $scopedRows, $retiredRanges);
    }

    /**
     * 退役历史须从区间起点连续记账，且已应用部分只能是前缀、回退部分只能是尾部；
     * 区间之前的活动版本是它的前置，状态不得落后于退役历史。
     *
     * @param list<MigrationFile> $files
     * @param list<LedgerRow> $rows
     * @param list<RetiredVersionRange> $retiredRanges
     * @return list<string>
     */
    private static function retiredGaps(string $namespace, array $files, array $rows, array $retiredRanges): array
    {
        $statuses = [];
        foreach ($rows as $row) {
            $statuses[(int) $row->version] = $row->status;
        }
        $problems = [];
        foreach ($retiredRanges as $range) {
            $recorded = array_filter(array_keys($statuses), $range->contains(...));
            if ($recorded === []) {
                continue;
            }
            $expected = range($range->from, max($recorded));
            foreach ($files as $file) {
                if ((int) $file->version < $range->from) {
                    $expected[] = (int) $file->version;
                }
            }
            sort($expected, SORT_NUMERIC);
            $isRolledBack = false;
            foreach ($expected as $number) {
                $status = $statuses[$number] ?? null;
                $version = str_pad((string) $number, 4, '0', STR_PAD_LEFT);
                if ($status === null) {
                    $problems[] = "命名空间 {$namespace} 的退役历史 {$range->label()} 缺少前置版本 {$version} 的账本行";
                } elseif ($isRolledBack && $status === 'applied') {
                    $problems[] = "命名空间 {$namespace} 的版本 {$version} 已应用，但更早的版本已回退，退役历史顺序错乱";
                }
                $isRolledBack = $isRolledBack || $status === 'rolled_back';
            }
        }

        return $problems;
    }

    /**
     * 找出账本中存在、但未在当前加载目录声明的未知命名空间（P0-01：进入诊断，禁止静默忽略）。
     *
     * @param list<string> $knownNamespaces
     * @param list<LedgerRow> $rows
     * @return list<string>
     */
    public static function unknownNamespaces(array $knownNamespaces, array $rows): array
    {
        $known = array_fill_keys($knownNamespaces, true);
        $unknown = [];
        foreach ($rows as $row) {
            if (!isset($known[$row->namespace])) {
                $unknown[$row->namespace] = true;
            }
        }
        $list = array_keys($unknown);
        sort($list, SORT_STRING);

        return $list;
    }

    /**
     * 检查账本中是否包含落在宿主退役编号区间内的历史行（P0-09）。
     *
     * @param list<LedgerRow> $rows
     * @param list<RetiredVersionRange> $retiredRanges
     * @return list<string>
     */
    public static function retiredLedgerDiagnostics(
        string $namespace,
        array $rows,
        array $retiredRanges,
    ): array {
        $diagnostics = [];
        foreach ($rows as $row) {
            if ($row->namespace !== $namespace) {
                continue;
            }
            foreach ($retiredRanges as $range) {
                if (!$range->containsVersion($row->version)) {
                    continue;
                }
                $stateProblem = null;
                if ($row->status === 'failed') {
                    $stateProblem = 'failed 记录证明原迁移执行中断，checksum 只能证明文件身份，不能证明 SQL 已完成';
                } elseif (!in_array($row->status, ['applied', 'rolled_back'], true)) {
                    $stateProblem = "status 非法：{$row->status}";
                } elseif ($row->status === 'applied' && $row->direction !== 'up') {
                    $stateProblem = "applied 行 direction 非法：{$row->direction}";
                } elseif ($row->status === 'rolled_back' && $row->direction !== 'down') {
                    $stateProblem = "rolled_back 行 direction 非法：{$row->direction}";
                } elseif ($row->status === 'applied' && str_ends_with($row->filename, '.down.sql')) {
                    $stateProblem = 'applied 行不得绑定 down 文件';
                } elseif ($row->status === 'rolled_back' && !str_ends_with($row->filename, '.down.sql')) {
                    $stateProblem = 'rolled_back 行必须绑定 down 文件';
                }
                if ($stateProblem !== null) {
                    $diagnostics[] = "账本 {$row->namespace}/{$row->version}（{$row->filename}）"
                        . "落在宿主退役编号区间 {$range->label()} 内且状态证据不完整：{$stateProblem}";
                    break;
                }
                if (!$range->isVerifiedRetiredRow($row->version, $row->filename, $row->checksum)) {
                    $diagnostics[] = "账本 {$row->namespace}/{$row->version}（{$row->filename}）"
                        . "落在宿主退役编号区间 {$range->label()} 内且未通过可信退役清单核验：需先完成历史接管，禁止复用编号";
                    break;
                }
            }
        }

        return $diagnostics;
    }

    /**
     * 违例列表 + 人工修复指引，拼成拒绝执行的报错文本。
     *
     * @param list<string> $problems
     */
    public static function guidance(array $problems): string
    {
        $lines = array_merge(['半成品库检测未通过，拒绝继续执行：'], $problems);
        $lines[] = '修复指引（按违例类型处理，修完重跑）：';
        $lines[] = '- failed 记录：该迁移上次执行中断。failed 行只读兼容并阻断；'
            . '不得手填 applied/rolled_back，须从恢复点恢复或由独立运维修复流程接管。';
        $lines[] = '- checksum 不符：确认是不是有人改了已入仓迁移；是则改回原文'
            . '（已发布迁移不改内容）。库内结构与文件确实不一致时，停止迁移并由独立运维修复流程接管。';
        $lines[] = '- 序列断档/丢行：人工核对每份迁移的实际状态；CLI 不提供忽略检查或手填账本开关。';

        return implode("\n", $lines);
    }
}
