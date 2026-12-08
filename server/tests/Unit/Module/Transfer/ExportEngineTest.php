<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Transfer;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Transfer\CsvExportCodec;
use Sandadmin\Module\Transfer\ExportAccess;
use Sandadmin\Module\Transfer\ExportColumn;
use Sandadmin\Module\Transfer\ExportEngine;
use Sandadmin\Module\Transfer\ExportRequest;
use Sandadmin\Module\Transfer\ExportState;
use Sandadmin\Module\Transfer\ExportTask;
use Sandadmin\Module\Transfer\MemoryExportSource;
use Sandadmin\Module\Transfer\MemoryTaskStore;
use Sandadmin\Module\Transfer\StreamOutput;
use Sandadmin\Module\Transfer\TransferException;

final class ExportEngineTest extends TestCase
{
    public function testPermissionTrimsColumnsAndSensitiveValuesAreMasked(): void
    {
        $rows = [[
            'name' => '张三',
            'phone' => '13800000000',
            'secret' => 'api-secret',
            'note' => '普通',
        ]];
        [$csv, $summary] = self::export($rows, self::access(true), 10);

        self::assertSame(['name', 'phone', 'note'], $summary->columns);
        self::assertStringNotContainsString('secret', $csv);
        self::assertStringNotContainsString('13800000000', $csv);
        self::assertStringContainsString('[已脱敏]', $csv);

        [$trimmed, $summary] = self::export($rows, self::access(false), 10);
        self::assertSame(['name', 'note'], $summary->columns);
        self::assertStringNotContainsString('[已脱敏]', $trimmed);
    }

    public function testCursorBatchesWriteLargeResultWithoutHoldingRows(): void
    {
        $rows = [];
        for ($index = 1; $index <= 5; $index++) {
            $rows[] = ['name' => '用户' . $index, 'phone' => '1300000000' . $index, 'secret' => 'x', 'note' => 'n'];
        }

        [$csv, $summary] = self::export($rows, self::access(true), 2);

        self::assertSame(5, $summary->rowsWritten);
        self::assertSame(3, $summary->batchCount);
        self::assertSame(6, substr_count($csv, "\r\n"));
    }

    public function testFormulaCellsAreEscapedInEveryShape(): void
    {
        $inputs = ['=1+1', '+1', '-1', '@cmd', "\x00=cmd", "\x01abc", "\n=cmd", "\xE2\x80\x8B=cmd", "\xFF=cmd", " \t+cmd", '＝1', '＋1', '－1', '＠cmd', '−1'];
        $rows = [];
        foreach ($inputs as $input) {
            $rows[] = ['name' => $input, 'phone' => '1', 'secret' => 'x', 'note' => 'n'];
        }

        [$csv] = self::export($rows, self::access(true), 20);
        $lines = explode("\r\n", trim($csv));
        array_shift($lines);

        foreach ($lines as $line) {
            self::assertStringStartsWith('"' . "'", $line);
        }
        self::assertCount(count($inputs), $lines);
    }

    public function testOrgMismatchRejected(): void
    {
        $source = new MemoryExportSource('org-b', [['name' => '张三']]);
        $stream = fopen('php://memory', 'wb+');
        self::assertIsResource($stream);

        $this->expectException(TransferException::class);
        (new ExportEngine(new CsvExportCodec()))->run(
            $source,
            self::access(true),
            self::columns(),
            new StreamOutput($stream),
            new ExportRequest('org-a', 10),
        );
    }

    public function testNoAllowedColumnRejected(): void
    {
        $access = new class implements ExportAccess {
            public function allows(string $permission): bool
            {
                return false;
            }
        };
        $stream = fopen('php://memory', 'wb+');
        self::assertIsResource($stream);

        $this->expectException(TransferException::class);
        (new ExportEngine(new CsvExportCodec()))->run(
            new MemoryExportSource('org-a', [['name' => '张三']]),
            $access,
            [new ExportColumn('secret', '密钥', 'system:user:read_secret', true)],
            new StreamOutput($stream),
            new ExportRequest('org-a', 10),
        );
    }

    public function testExportTasksStayInsideTheirOrg(): void
    {
        $store = new MemoryTaskStore();
        $store->add(new ExportTask('1001', 'org-a', 'users', ExportState::Queued));
        $store->add(new ExportTask('1002', 'org-b', 'users', ExportState::Queued));
        $store->add(new ExportTask('1003', 'org-a', 'users', ExportState::Queued));

        self::assertNotNull($store->find('org-a', '1001'));
        self::assertNull($store->find('org-a', '1002'));
        self::assertCount(2, $store->listFor('org-a'));
        self::assertSame('1003', $store->listFor('org-a')[0]->id);
        self::assertCount(1, $store->listFor('org-a', 1));
    }

    public function testExportTaskRejectsIdBeyondSignedBigint(): void
    {
        $this->expectException(TransferException::class);
        new ExportTask('9223372036854775808', 'org-a', 'users', ExportState::Queued);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array{string, \Sandadmin\Module\Transfer\ExportSummary}
     */
    private static function export(array $rows, ExportAccess $access, int $batchSize): array
    {
        $stream = fopen('php://memory', 'wb+');
        self::assertIsResource($stream);
        $summary = (new ExportEngine(new CsvExportCodec()))->run(
            new MemoryExportSource('org-a', $rows),
            $access,
            self::columns(),
            new StreamOutput($stream),
            new ExportRequest('org-a', $batchSize),
        );
        rewind($stream);
        $csv = stream_get_contents($stream);
        self::assertIsString($csv);
        fclose($stream);

        return [$csv, $summary];
    }

    private static function access(bool $canRead): ExportAccess
    {
        return new class($canRead) implements ExportAccess {
            public function __construct(private readonly bool $canRead)
            {
            }

            public function allows(string $permission): bool
            {
                if ($permission === 'system:user:read_sensitive') {
                    return $this->canRead;
                }

                return $permission === 'system:user:read';
            }
        };
    }

    /** @return list<ExportColumn> */
    private static function columns(): array
    {
        return [
            new ExportColumn('name', '姓名'),
            new ExportColumn('phone', '手机号', 'system:user:read_sensitive', true),
            new ExportColumn('secret', '密钥', 'system:user:read_secret', true),
            new ExportColumn('note', '备注', 'system:user:read'),
        ];
    }
}
