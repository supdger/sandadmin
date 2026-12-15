<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Transfer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Id\LeasedSnowflakeIssuer;
use Sandadmin\Infra\Transfer\CsvExportCodec;
use Sandadmin\Infra\Transfer\DbalDedupeStore;
use Sandadmin\Infra\Transfer\DbalExportSource;
use Sandadmin\Infra\Transfer\DbalBatchWriter;
use Sandadmin\Infra\Transfer\DbalRowWriter;
use Sandadmin\Infra\Transfer\DbalImportTransaction;
use Sandadmin\Module\Transfer\ExportAccess;
use Sandadmin\Module\Transfer\ExportColumn;
use Sandadmin\Module\Transfer\ExportEngine;
use Sandadmin\Module\Transfer\ExportRequest;
use Sandadmin\Module\Transfer\ImportEngine;
use Sandadmin\Module\Transfer\ImportField;
use Sandadmin\Module\Transfer\ImportFieldType;
use Sandadmin\Module\Transfer\ImportFormat;
use Sandadmin\Module\Transfer\ImportQuota;
use Sandadmin\Module\Transfer\ImportSchema;
use Sandadmin\Module\Transfer\StreamInput;
use Sandadmin\Module\Transfer\StreamOutput;
use Sandadmin\Tests\Integration\Support\IntegrationSnowflakeFactory;

final class TransferIntegrationTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('导入导出集成测试必须提供 SAND_TEST_DB_URL');
        }
        $this->connection = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        IntegrationSnowflakeFactory::ensureRuntime();
        $this->connection->executeStatement('DELETE FROM sand_system_import_claim');
        $this->connection->executeStatement('DROP TABLE IF EXISTS sand_test_import_row');
        $this->connection->executeStatement(
            'CREATE TEMPORARY TABLE sand_test_import_row ('
            . 'org_key varchar(64) NOT NULL, external_id varchar(64) NOT NULL,'
            . ' name varchar(128) NOT NULL, secret varchar(128) NULL,'
            . ' PRIMARY KEY (org_key, external_id))',
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->executeStatement('DROP TABLE IF EXISTS sand_test_import_row');
            $this->connection->close();
        }
    }

    public function testCsvImportRowsCanFlowIntoDatabaseCursorExport(): void
    {
        $rowWriter = new TransferRowWriter();
        $engine = $this->engine($rowWriter);
        $result = $engine->run(
            self::input("external_id,name,secret\na1,=cmd,top-secret\na2,李四,plain\n"),
            ImportFormat::Csv,
            new ImportQuota(10000, 10, 1),
            'org-a',
            'users',
            new DbalBatchWriter($this->connection, $rowWriter),
            new DbalImportTransaction($this->connection),
        );
        self::assertSame(2, $result->rowsAccepted);
        $this->connection->executeStatement(
            "INSERT INTO sand_test_import_row (org_key, external_id, name, secret) VALUES ('org-b', 'b1', '越权行', 'x')",
        );

        $output = fopen('php://memory', 'wb+');
        self::assertIsResource($output);
        $summary = (new ExportEngine(new CsvExportCodec()))->run(
            new DbalExportSource($this->connection, 'org-a', 'sand_test_import_row', ['external_id', 'name', 'secret'], 'org_key', 'external_id'),
            self::access(),
            [
                new ExportColumn('external_id', '外部编号'),
                new ExportColumn('name', '姓名'),
                new ExportColumn('secret', '密钥', 'system:user:read_secret', true),
            ],
            new StreamOutput($output),
            new ExportRequest('org-a', 1),
        );
        rewind($output);
        $csv = stream_get_contents($output);

        self::assertSame(2, $summary->rowsWritten);
        self::assertSame(2, $summary->batchCount);
        self::assertIsString($csv);
        self::assertStringContainsString('李四', $csv);
        self::assertStringContainsString('"' . "'=cmd\"", $csv);
        self::assertStringContainsString('[已脱敏]', $csv);
        self::assertStringNotContainsString('top-secret', $csv);
        self::assertStringNotContainsString('越权行', $csv);
    }

    public function testWholeImportRollsBackRowsAndClaimsAfterLaterBatchFailure(): void
    {
        $rowWriter = new TransferRowWriter('a4');
        $engine = $this->engine($rowWriter);

        try {
            $engine->run(
                self::input("external_id,name,secret\na1,一,x\na2,二,x\na3,三,x\na4,四,x\na5,五,x\n"),
                ImportFormat::Csv,
                new ImportQuota(10000, 10, 2),
                'org-a',
                'users',
                new DbalBatchWriter($this->connection, $rowWriter),
                new DbalImportTransaction($this->connection),
            );
            self::fail('导入失败没有向上抛出');
        } catch (\RuntimeException) {
        }

        self::assertSame(0, $this->rowCount());
        self::assertSame(0, $this->claimCount());
    }

    public function testSingleBatchRollsBackWithoutTouchingCommittedBatch(): void
    {
        $rowWriter = new TransferRowWriter('a4');
        $engine = $this->engine($rowWriter);

        try {
            $engine->run(
                self::input("external_id,name,secret\na1,一,x\na2,二,x\na3,三,x\na4,四,x\n"),
                ImportFormat::Csv,
                new ImportQuota(10000, 10, 2),
                'org-a',
                'users',
                new DbalBatchWriter($this->connection, $rowWriter),
            );
            self::fail('批次失败没有向上抛出');
        } catch (\RuntimeException) {
        }

        self::assertSame(2, $this->rowCount());
        self::assertSame(2, $this->claimCount());
        self::assertSame(0, $this->claimCount('a3'));
        self::assertSame(0, $this->claimCount('a4'));
    }

    private function engine(TransferRowWriter $rowWriter): ImportEngine
    {
        return new ImportEngine($this->schema(), new DbalDedupeStore($this->connection, new LeasedSnowflakeIssuer()));
    }

    private function schema(): ImportSchema
    {
        return new ImportSchema([
            new ImportField('external_id', ImportFieldType::Text),
            new ImportField('name', ImportFieldType::Text),
            new ImportField('secret', ImportFieldType::Text),
        ], ['external_id']);
    }

    private static function input(string $csv): StreamInput
    {
        $stream = fopen('php://memory', 'rb+');
        self::assertIsResource($stream);
        fwrite($stream, $csv);
        rewind($stream);

        return new StreamInput($stream);
    }

    private static function access(): ExportAccess
    {
        return new class implements ExportAccess {
            public function allows(string $permission): bool
            {
                return true;
            }
        };
    }

    private function rowCount(): int
    {
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM sand_test_import_row');
        self::assertIsNumeric($count);

        return (int) $count;
    }

    private function claimCount(string $externalId = ''): int
    {
        if ($externalId === '') {
            $count = $this->connection->fetchOne('SELECT COUNT(*) FROM sand_system_import_claim');
        } else {
            $hash = hash('sha256', (string) json_encode(['external_id' => $externalId], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            $count = $this->connection->fetchOne(
                'SELECT COUNT(*) FROM sand_system_import_claim WHERE claim_hash = :hash',
                ['hash' => $hash],
            );
        }
        self::assertIsNumeric($count);

        return (int) $count;
    }
}

/** 真实写库的负例行写入器：先落当前行，再按指定外部编号制造数据库侧批次失败。 */
final class TransferRowWriter implements DbalRowWriter
{
    public function __construct(private readonly ?string $failExternalId = null)
    {
    }

    public function write(Connection $connection, array $row, string $orgKey, string $kind): void
    {
        $externalId = $row['external_id'] ?? '';
        $name = $row['name'] ?? '';
        $secret = $row['secret'] ?? null;
        if (!is_string($externalId) || !is_string($name) || (!is_string($secret) && $secret !== null)) {
            throw new \RuntimeException('导入行类型非法');
        }
        $connection->executeStatement(
            'INSERT INTO sand_test_import_row (org_key, external_id, name, secret) VALUES (:org_key, :external_id, :name, :secret)',
            ['org_key' => $orgKey, 'external_id' => $externalId, 'name' => $name, 'secret' => $secret],
        );
        if ($externalId === $this->failExternalId) {
            throw new \RuntimeException('数据库侧批次写入失败');
        }
    }
}
