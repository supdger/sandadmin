<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Migration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Migration\LedgerConsistency;
use Sandadmin\Infra\Migration\LedgerRow;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationFile;
use Sandadmin\Infra\Migration\RetiredMigrationManifest;

/**
 * 半成品库检测：failed 记录、checksum 不符、账本/文件断档、非法 status
 * 都必须报违例；干净账本与「应用到前缀 + 尾部 rolled_back」必须放行。
 */
final class LedgerConsistencyTest extends TestCase
{
    /** @var list<MigrationFile> */
    private array $files;

    protected function setUp(): void
    {
        $this->files = MigrationCatalog::load(['host' => __DIR__ . '/fixtures/migrations'])->all();
    }

    public function testEmptyLedgerIsConsistent(): void
    {
        self::assertSame([], LedgerConsistency::problems($this->files, []));
    }

    public function testAppliedPrefixIsConsistent(): void
    {
        $rows = [
            $this->row('0001', 'applied', $this->files[0]->checksum),
            $this->row('0002', 'applied', $this->files[1]->checksum),
        ];
        self::assertSame([], LedgerConsistency::problems($this->files, $rows));
    }

    public function testAppliedPrefixWithRolledBackTailIsConsistent(): void
    {
        $rows = [
            $this->row('0001', 'applied', $this->files[0]->checksum),
            $this->row('0002', 'applied', $this->files[1]->checksum),
            $this->row('0003', 'rolled_back', 'x', 'down'),
        ];
        // 0003 无回退文件：checksum 无法核对，不报错
        self::assertSame([], LedgerConsistency::problems($this->files, $rows));
    }

    public function testFailedRowIsReported(): void
    {
        $rows = [
            $this->row('0001', 'applied', $this->files[0]->checksum),
            $this->row('0002', 'failed', $this->files[1]->checksum),
        ];
        $problems = LedgerConsistency::problems($this->files, $rows);
        self::assertNotEmpty($problems);
        self::assertStringContainsString('failed', implode("\n", $problems));
    }

    public function testChecksumMismatchOnAppliedFileIsReported(): void
    {
        $rows = [
            $this->row('0001', 'applied', 'deadbeef'),
        ];
        $problems = LedgerConsistency::problems($this->files, $rows);
        self::assertStringContainsString('被改动', implode("\n", $problems));
    }

    public function testChecksumMismatchOnDownFileIsReported(): void
    {
        $rows = [
            $this->row('0001', 'applied', $this->files[0]->checksum),
            $this->row('0002', 'rolled_back', 'deadbeef', 'down'),
        ];
        $problems = LedgerConsistency::problems($this->files, $rows);
        self::assertStringContainsString('回退文件被改动', implode("\n", $problems));
    }

    public function testMissingFileIsReported(): void
    {
        $rows = [$this->row('0099', 'applied', 'x')];
        $problems = LedgerConsistency::problems($this->files, $rows);
        self::assertStringContainsString('找不到对应文件', implode("\n", $problems));
    }

    public function testGapInAppliedSequenceIsReported(): void
    {
        $rows = [
            $this->row('0001', 'applied', $this->files[0]->checksum),
            $this->row('0003', 'applied', 'x'),
        ];
        $problems = LedgerConsistency::problems($this->files, $rows);
        self::assertStringContainsString('对不上', implode("\n", $problems));
    }

    public function testUnrecordedVersionBelowRecordedIsReported(): void
    {
        // 0003 有账本行（rolled_back）但 0002 没有任何行：账本丢行
        $rows = [
            $this->row('0001', 'applied', $this->files[0]->checksum),
            $this->row('0003', 'rolled_back', 'x', 'down'),
        ];
        $problems = LedgerConsistency::problems($this->files, $rows);
        self::assertStringContainsString('没有账本行', implode("\n", $problems));
    }

    public function testInvalidStatusIsReported(): void
    {
        $rows = [$this->row('0001', 'weird', 'x')];
        $problems = LedgerConsistency::problems($this->files, $rows);
        self::assertStringContainsString('非法', implode("\n", $problems));
    }

    public function testRowsOutsideCatalogNamespacesDoNotRequireLocalFiles(): void
    {
        // 插件执行器只装载本插件目录，但宿主/其他插件迁移共用同一本账；
        // 目录外命名空间的正常已记账行不能误判成丢文件。
        $rows = [$this->row('0001', 'applied', 'foreign-checksum', 'up', 'other-plugin')];
        self::assertSame([], LedgerConsistency::problems($this->files, $rows));
    }

    public function testFailedRowOutsideCatalogNamespacesStillBlocks(): void
    {
        $rows = [$this->row('0001', 'failed', 'foreign-checksum', 'up', 'other-plugin')];
        $problems = LedgerConsistency::problems($this->files, $rows);
        self::assertStringContainsString('failed', implode("\n", $problems));
    }

    public function testRetiredVersionsMayBeSkippedOrKeptAsContinuousHistory(): void
    {
        // 0015–0040 为 D01 退役区间，0041 为退役区间后的首个真实活跃迁移。
        $files = MigrationCatalog::load(['host' => dirname(__DIR__, 4) . '/database/migrations'])->forNamespace('host');
        $checksums = array_column(
            array_map(static fn (MigrationFile $file): array => [$file->version, $file->checksum], $files),
            1,
            0,
        );
        $versions = static fn (int $from, int $to): array => array_map(
            static fn (int $number): string => sprintf('%04d', $number),
            range($from, $to),
        );

        foreach ([14, 25, 40] as $through) {
            self::assertSame([], LedgerConsistency::problems($files, $this->appliedRows([...$versions(1, $through), '0041'], $checksums)));
        }
        foreach ([[...$versions(1, 14), '0016', '0041'], [...$versions(1, 13), '0015'], [...$versions(1, 13), '0041']] as $gap) {
            self::assertNotSame([], LedgerConsistency::problems($files, $this->appliedRows($gap, $checksums)));
        }
        $tampered = [...$this->appliedRows($versions(1, 14), $checksums), $this->row('0015', 'applied', 'deadbeef')];
        self::assertStringContainsString('被改动', implode("\n", LedgerConsistency::problems($files, $tampered)));
    }

    /** @param list<array{string, string, string}> $entries 版本、文件版本、状态 */
    #[DataProvider('retiredHistories')]
    public function testRetiredHistoryMustMatchTrustedManifest(array $entries, ?string $expected): void
    {
        $baseDir = dirname(__DIR__, 4) . '/database/migrations';
        foreach ([[MigrationDialect::Postgres, $baseDir], [MigrationDialect::Mysql, $baseDir . '/mysql']] as [$dialect, $dir]) {
            $ranges = RetiredMigrationManifest::loadForDirectory($dir, $dialect)->ranges();
            $files = MigrationCatalog::load(['host' => $dir], ['host' => $ranges])->forNamespace('host');
            $hashes = $ranges[0]->frozenFileHashes;
            foreach ($files as $file) {
                $hashes[$file->name] = $file->checksum;
                if ($file->hasDown()) {
                    $hashes[(string) $file->downName] = $file->downChecksum();
                }
            }
            $rows = [];
            foreach ($entries as [$version, $fileVersion, $status]) {
                $isDown = $status === 'rolled_back';
                foreach ($hashes as $name => $hash) {
                    if (str_starts_with($name, $fileVersion . '_') && str_ends_with($name, '.down.sql') === $isDown) {
                        $rows[] = new LedgerRow('host', $version, $name, $hash, $isDown ? 'down' : 'up', $status, '1.0.0', 'tester', '2026-11-19 00:00:00+00', 1);
                    }
                }
            }
            self::assertCount(count($entries), $rows);
            $problems = LedgerConsistency::problemsForNamespace('host', $files, $rows, $ranges);
            if ($expected === null) {
                self::assertSame([], $problems);
            } else {
                self::assertStringContainsString($expected, implode("\n", $problems));
            }
        }
    }

    /** @return iterable<string, array{list<array{string, string, string}>, ?string}> */
    public static function retiredHistories(): iterable
    {
        $span = static function (int $from, int $to, string $status = 'applied'): array {
            $entries = [];
            foreach (range($from, $to) as $number) {
                $version = sprintf('%04d', $number);
                $entries[] = [$version, $version, $status];
            }

            return $entries;
        };
        yield '空账本' => [[], null];
        yield '纯净核心新装' => [[...$span(1, 14), ...$span(41, 49)], null];
        yield '退役前缀中止' => [$span(1, 27), null];
        yield '部分退役后续编' => [[...$span(1, 27), ...$span(41, 42)], null];
        yield '完整历史' => [$span(1, 49), null];
        yield '退役尾部回退' => [[...$span(1, 20), ...$span(21, 23, 'rolled_back')], null];
        yield '退役区间缺行' => [[...$span(1, 20), ...$span(22, 41)], '缺少前置版本 0021'];
        yield '退役区间缺首行' => [[...$span(1, 14), ...$span(16, 16)], '缺少前置版本 0015'];
        yield '退役历史缺前置活动行' => [[...$span(1, 13), ...$span(15, 15)], '缺少前置版本 0014'];
        yield '版本错配文件' => [[...$span(1, 14), ['0015', '0016', 'applied'], ['0016', '0015', 'applied']], '未通过可信退役清单核验'];
        yield '回退后仍有应用' => [[...$span(1, 20), ...$span(21, 21, 'rolled_back'), ...$span(22, 22)], '顺序错乱'];
        yield '同版本两条' => [[...$span(1, 14), ...$span(41, 42), ...$span(42, 42, 'rolled_back')], '存在多条同版本记录'];
    }

    /**
     * @param list<string> $versions
     * @param array<string, string> $checksums
     * @return list<LedgerRow>
     */
    private function appliedRows(array $versions, array $checksums): array
    {
        return array_map(
            fn (string $version): LedgerRow => $this->row($version, 'applied', $checksums[$version]),
            $versions,
        );
    }

    public function testGuidanceContainsRepairHints(): void
    {
        $text = LedgerConsistency::guidance(['样例违例']);
        self::assertStringContainsString('修复指引', $text);
        self::assertStringContainsString('样例违例', $text);
    }

    /**
     * @param 'up'|'down' $direction
     */
    private function row(
        string $version,
        string $status,
        string $checksum,
        string $direction = 'up',
        string $namespace = 'host',
    ): LedgerRow {
        return new LedgerRow(
            $namespace,
            $version,
            $version . '_x.sql',
            $checksum,
            $direction,
            $status,
            '1.0.0',
            'tester',
            '2026-11-19 00:00:00+00',
            1,
        );
    }
}
