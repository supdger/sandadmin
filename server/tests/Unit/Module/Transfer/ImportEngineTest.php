<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Transfer;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Transfer\ImportEngine;
use Sandadmin\Module\Transfer\ImportField;
use Sandadmin\Module\Transfer\ImportFieldType;
use Sandadmin\Module\Transfer\ImportFormat;
use Sandadmin\Module\Transfer\ImportQuota;
use Sandadmin\Module\Transfer\ImportSchema;
use Sandadmin\Module\Transfer\MemoryDedupeStore;
use Sandadmin\Module\Transfer\StreamInput;
use Sandadmin\Module\Transfer\TransferException;

final class ImportEngineTest extends TestCase
{
    public function testCsvImportsInExactBatchBoundaries(): void
    {
        [$engine] = self::engine();
        $csv = "external_id,name,age,active,meta\n"
            . "a1,张三,30,true,\"{\"\"x\"\":1}\"\n"
            . "a2,李四,31,false,\"{\"\"x\"\":2}\"\n"
            . "a3,王五,32,true,\"{\"\"x\"\":3}\"\n";
        $writer = new RecordingImportWriter();

        $result = $engine->run(
            self::input($csv),
            ImportFormat::Csv,
            new ImportQuota(10000, 10, 2),
            'org-a',
            'users',
            $writer,
        );

        self::assertSame(3, $result->rowsRead);
        self::assertSame(3, $result->rowsAccepted);
        self::assertSame(2, $result->batchCount);
        self::assertCount(2, $writer->batches[0]);
        self::assertCount(1, $writer->batches[1]);
        self::assertSame(30, $writer->batches[0][0]['age']);
        self::assertSame(['x' => 1], $writer->batches[0][0]['meta']);
    }

    public function testCsvErrorsCarryExactPhysicalLineAndField(): void
    {
        [$engine] = self::engine();
        $csv = "external_id,name,age,active,meta\n"
            . "a1,\"hello\nworld\",20,true,\"{}\"\n"
            . "bad,,x,true,\"{}\"\n";

        $result = $engine->run(
            self::input($csv),
            ImportFormat::Csv,
            new ImportQuota(10000, 10, 2),
            'org-a',
            'users',
            new RecordingImportWriter(),
        );

        self::assertSame(2, $result->rowsRead);
        self::assertSame(1, $result->rowsAccepted);
        self::assertSame(4, $result->issues[0]->line);
        self::assertSame('age', $result->issues[0]->field);
        self::assertSame('INVALID_VALUE', $result->issues[0]->code);
    }

    public function testCsvUnknownExtraColumnRejectedBySchema(): void
    {
        [$engine] = self::engine();
        $csv = "external_id,name,age,active,meta\n"
            . "a1,张三,30,true,\"{}\",surprise\n";

        $result = $engine->run(
            self::input($csv),
            ImportFormat::Csv,
            new ImportQuota(10000, 10, 2),
            'org-a',
            'users',
            new RecordingImportWriter(),
        );

        self::assertSame('_extra', $result->issues[0]->field);
        self::assertSame('UNKNOWN_FIELD', $result->issues[0]->code);
        self::assertSame(0, $result->rowsAccepted);
    }

    public function testDuplicateRowsAreIdempotentWithinOrg(): void
    {
        [$engine] = self::engine();
        $csv = "external_id,name,age,active,meta\n"
            . "a1,张三,30,true,\"{}\"\n"
            . "a1,张三,30,true,\"{}\"\n";

        $result = $engine->run(
            self::input($csv),
            ImportFormat::Csv,
            new ImportQuota(10000, 10, 2),
            'org-a',
            'users',
            new RecordingImportWriter(),
        );

        self::assertSame(1, $result->rowsAccepted);
        self::assertSame(1, $result->rowsDuplicate);
    }

    public function testFailedBatchWriteReleasesClaimsForRetry(): void
    {
        [$engine] = self::engine();
        $csv = "external_id,name,age,active,meta\na1,张三,30,true,\"{}\"\n";
        $writer = new RecordingImportWriter();
        $writer->failures = 1;

        try {
            $engine->run(self::input($csv), ImportFormat::Csv, new ImportQuota(10000, 10, 2), 'org-a', 'users', $writer);
            self::fail('批次写入失败被吞掉');
        } catch (\RuntimeException) {
        }

        $result = $engine->run(self::input($csv), ImportFormat::Csv, new ImportQuota(10000, 10, 2), 'org-a', 'users', $writer);
        self::assertSame(1, $result->rowsAccepted);
        self::assertSame(0, $result->rowsDuplicate);
        self::assertCount(1, $writer->batches);
    }

    public function testQuotaAbortReleasesUnwrittenClaimsForRetry(): void
    {
        [$engine] = self::engine();
        $csv = "external_id,name,age,active,meta\n"
            . "a1,张三,30,true,\"{}\"\n"
            . "a2,李四,31,true,\"{}\"\n";

        try {
            $engine->run(self::input($csv), ImportFormat::Csv, new ImportQuota(10000, 1, 10), 'org-a', 'users', new RecordingImportWriter());
            self::fail('行数配额没有中止导入');
        } catch (TransferException) {
        }

        $result = $engine->run(self::input($csv), ImportFormat::Csv, new ImportQuota(10000, 10, 10), 'org-a', 'users', new RecordingImportWriter());
        self::assertSame(2, $result->rowsAccepted);
        self::assertSame(0, $result->rowsDuplicate);
    }

    public function testSameKeyInDifferentOrgIsNotDuplicate(): void
    {
        [$engine] = self::engine();
        $csv = "external_id,name,age,active,meta\na1,张三,30,true,\"{}\"\n";

        foreach (['org-a', 'org-b'] as $orgKey) {
            $result = $engine->run(
                self::input($csv),
                ImportFormat::Csv,
                new ImportQuota(10000, 10, 2),
                $orgKey,
                'users',
                new RecordingImportWriter(),
            );
            self::assertSame(1, $result->rowsAccepted);
            self::assertSame(0, $result->rowsDuplicate);
        }
    }

    public function testJsonArrayStreamsRowsAndLocatesInvalidLine(): void
    {
        [$engine] = self::engine();
        $json = "[\n"
            . " {\"external_id\":\"a1\",\"name\":\"张三\",\"age\":30,\"active\":true,\"meta\":{\"x\":1}},\n"
            . " {\"external_id\":\"bad\",\"name\":\"李四\",\"age\":\"x\",\"active\":false,\"meta\":{}}\n"
            . "]\n";

        $result = $engine->run(
            self::input($json),
            ImportFormat::Json,
            new ImportQuota(10000, 10, 2),
            'org-a',
            'users',
            new RecordingImportWriter(),
        );

        self::assertSame(2, $result->rowsRead);
        self::assertSame(1, $result->rowsAccepted);
        self::assertSame(3, $result->issues[0]->line);
        self::assertSame('age', $result->issues[0]->field);
    }

    public function testNdjsonReadsLastLineNumber(): void
    {
        [$engine] = self::engine();
        $json = "{\"external_id\":\"a1\",\"name\":\"张三\",\"age\":30,\"active\":true,\"meta\":{}}\n"
            . "{\"external_id\":\"bad\",\"name\":\"李四\",\"age\":\"x\",\"active\":false,\"meta\":{}}";

        $result = $engine->run(
            self::input($json),
            ImportFormat::Json,
            new ImportQuota(10000, 10, 2),
            'org-a',
            'users',
            new RecordingImportWriter(),
        );

        self::assertSame(2, $result->rowsRead);
        self::assertSame(2, $result->issues[0]->line);
    }

    public function testMalformedJsonBecomesLineIssue(): void
    {
        [$engine] = self::engine();
        $json = "[{\"external_id\":\"a1\"";

        $result = $engine->run(
            self::input($json),
            ImportFormat::Json,
            new ImportQuota(10000, 10, 2),
            'org-a',
            'users',
            new RecordingImportWriter(),
        );

        self::assertSame('_row', $result->issues[0]->field);
        self::assertSame('PARSE_FAILED', $result->issues[0]->code);
    }

    public function testRowQuotaRejectsImport(): void
    {
        [$engine] = self::engine();
        $csv = "external_id,name,age,active,meta\na1,张三,30,true,\"{}\"\na2,李四,31,true,\"{}\"\n";

        $this->expectException(TransferException::class);
        $engine->run(
            self::input($csv),
            ImportFormat::Csv,
            new ImportQuota(10000, 1, 1),
            'org-a',
            'users',
            new RecordingImportWriter(),
        );
    }

    public function testByteQuotaRejectsImport(): void
    {
        [$engine] = self::engine();
        $csv = "external_id,name,age,active,meta\na1,张三,30,true,\"{}\"\n";

        $this->expectException(TransferException::class);
        $engine->run(
            self::input($csv),
            ImportFormat::Csv,
            new ImportQuota(10, 10, 1),
            'org-a',
            'users',
            new RecordingImportWriter(),
        );
    }

    public function testIssueQuotaRejectsImportBeforeMemoryGrows(): void
    {
        [$engine] = self::engine();
        $csv = "external_id,name,age,active,meta\n"
            . "a1,,x,true,\"{}\"\n"
            . "a2,,x,true,\"{}\"\n";

        $this->expectException(TransferException::class);
        $engine->run(
            self::input($csv),
            ImportFormat::Csv,
            new ImportQuota(10000, 10, 1, 1),
            'org-a',
            'users',
            new RecordingImportWriter(),
        );
    }

    public function testIntegerOverflowIsRejectedAsInvalidValue(): void
    {
        [$engine] = self::engine();
        $csv = "external_id,name,age,active,meta\na1,张三,999999999999999999999999,true,\"{}\"\n";

        $result = $engine->run(
            self::input($csv),
            ImportFormat::Csv,
            new ImportQuota(10000, 10, 1),
            'org-a',
            'users',
            new RecordingImportWriter(),
        );

        self::assertSame('age', $result->issues[0]->field);
        self::assertSame('INVALID_VALUE', $result->issues[0]->code);
        self::assertSame(0, $result->rowsAccepted);
    }

    public function testJsonArrayRejectsTrailingContent(): void
    {
        [$engine] = self::engine();
        $json = "[{\"external_id\":\"a1\",\"name\":\"张三\",\"age\":30,\"active\":true,\"meta\":{}}] trailing";

        $result = $engine->run(
            self::input($json),
            ImportFormat::Json,
            new ImportQuota(10000, 10, 1),
            'org-a',
            'users',
            new RecordingImportWriter(),
        );

        self::assertSame('_row', $result->issues[0]->field);
        self::assertSame('PARSE_FAILED', $result->issues[0]->code);
    }

    public function testCsvJsonEmptyObjectAndArrayAreDistinctRows(): void
    {
        $schema = new ImportSchema([
            new ImportField('meta', ImportFieldType::Json),
        ], ['meta']);
        $engine = new ImportEngine($schema, new MemoryDedupeStore());

        $result = $engine->run(
            self::input("meta\n\"{}\"\n\"[]\"\n"),
            ImportFormat::Csv,
            new ImportQuota(10000, 10, 10),
            'org-a',
            'users',
            new RecordingImportWriter(),
        );

        self::assertSame(2, $result->rowsAccepted);
        self::assertSame(0, $result->rowsDuplicate);
    }

    public function testNestedJsonEmptyObjectAndArrayAreDistinctRows(): void
    {
        $schema = new ImportSchema([
            new ImportField('meta', ImportFieldType::Json),
        ], ['meta']);
        $engine = new ImportEngine($schema, new MemoryDedupeStore());
        $json = '[{"meta":{"x":{}}},{"meta":{"x":[]}}]';

        $result = $engine->run(
            self::input($json),
            ImportFormat::Json,
            new ImportQuota(10000, 10, 10),
            'org-a',
            'users',
            new RecordingImportWriter(),
        );

        self::assertSame(2, $result->rowsAccepted);
        self::assertSame(0, $result->rowsDuplicate);
    }

    public function testNulKeyOutsideDedupeFieldKeepsDuplicateDetection(): void
    {
        $schema = new ImportSchema([
            new ImportField('meta', ImportFieldType::Json),
            new ImportField('payload', ImportFieldType::Json, false),
        ], ['meta']);
        $engine = new ImportEngine($schema, new MemoryDedupeStore());
        $json = '[{"meta":{},"payload":{"\u0000x":1}},{"meta":{},"payload":{"safe":1}}]';

        $result = $engine->run(
            self::input($json),
            ImportFormat::Json,
            new ImportQuota(10000, 10, 10),
            'org-a',
            'users',
            new RecordingImportWriter(),
        );

        self::assertSame(1, $result->rowsAccepted);
        self::assertSame(1, $result->rowsDuplicate);
        self::assertSame([], $result->issues);
    }

    public function testDedupeKeyNormalizesJsonObjectOrder(): void
    {
        $schema = new ImportSchema([
            new ImportField('meta', ImportFieldType::Json),
        ], ['meta']);

        self::assertSame(
            $schema->dedupeKey(['meta' => ['a' => 1, 'b' => ['x' => 2, 'y' => 3]]]),
            $schema->dedupeKey(['meta' => ['b' => ['y' => 3, 'x' => 2], 'a' => 1]]),
        );
    }

    /** @return array{ImportEngine, MemoryDedupeStore} */
    private static function engine(): array
    {
        $store = new MemoryDedupeStore();

        return [new ImportEngine(self::schema(), $store), $store];
    }

    private static function schema(): ImportSchema
    {
        return new ImportSchema([
            new ImportField('external_id', ImportFieldType::Text, true, null, null, 50),
            new ImportField('name', ImportFieldType::Text, false, null, null, 50),
            new ImportField('age', ImportFieldType::Integer, false, 0, 150),
            new ImportField('active', ImportFieldType::Boolean, false),
            new ImportField('meta', ImportFieldType::Json, false),
        ], ['external_id']);
    }

    private static function input(string $text): StreamInput
    {
        $stream = fopen('php://memory', 'rb+');
        self::assertIsResource($stream);
        fwrite($stream, $text);
        rewind($stream);

        return new StreamInput($stream);
    }
}
