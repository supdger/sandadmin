<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Transfer;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Transfer\CsvExportCodec;
use Sandadmin\Module\Transfer\ExportAccess;
use Sandadmin\Module\Transfer\ExportColumn;
use Sandadmin\Module\Transfer\ExportEngine;
use Sandadmin\Module\Transfer\ExportRequest;
use Sandadmin\Module\Transfer\ImportBatchWriter;
use Sandadmin\Module\Transfer\ImportEngine;
use Sandadmin\Module\Transfer\ImportField;
use Sandadmin\Module\Transfer\ImportFieldType;
use Sandadmin\Module\Transfer\ImportFormat;
use Sandadmin\Module\Transfer\ImportQuota;
use Sandadmin\Module\Transfer\ImportSchema;
use Sandadmin\Module\Transfer\MemoryDedupeStore;
use Sandadmin\Module\Transfer\MemoryExportSource;
use Sandadmin\Module\Transfer\StreamInput;
use Sandadmin\Module\Transfer\StreamOutput;

final class TransferIntegrationTest extends TestCase
{
    public function testCsvImportRowsCanFlowIntoCursorExport(): void
    {
        $schema = new ImportSchema([
            new ImportField('external_id', ImportFieldType::Text),
            new ImportField('name', ImportFieldType::Text),
        ], ['external_id']);
        $engine = new ImportEngine($schema, new MemoryDedupeStore());
        $input = fopen('php://memory', 'rb+');
        self::assertIsResource($input);
        fwrite($input, "external_id,name\na1,张三\na2,李四\n");
        rewind($input);
        $writer = new class implements ImportBatchWriter {
            /** @var list<array<string, mixed>> */
            public array $rows = [];

            public function write(array $rows, string $orgKey, string $kind): void
            {
                foreach ($rows as $row) {
                    $this->rows[] = $row;
                }
            }
        };

        $result = $engine->run(
            new StreamInput($input),
            ImportFormat::Csv,
            new ImportQuota(10000, 10, 1),
            'org-a',
            'users',
            $writer,
        );
        self::assertSame(2, $result->rowsAccepted);

        $output = fopen('php://memory', 'wb+');
        self::assertIsResource($output);
        $access = new class implements ExportAccess {
            public function allows(string $permission): bool
            {
                return true;
            }
        };
        $summary = (new ExportEngine(new CsvExportCodec()))->run(
            new MemoryExportSource('org-a', $writer->rows),
            $access,
            [new ExportColumn('external_id', '外部编号'), new ExportColumn('name', '姓名')],
            new StreamOutput($output),
            new ExportRequest('org-a', 1),
        );
        rewind($output);
        $csv = stream_get_contents($output);

        self::assertSame(2, $summary->rowsWritten);
        self::assertSame(2, $summary->batchCount);
        self::assertIsString($csv);
        self::assertStringContainsString('张三', $csv);
    }
}
