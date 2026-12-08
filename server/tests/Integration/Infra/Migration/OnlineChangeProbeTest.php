<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Migration;

use PDO;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 5) . '/tools/check-db-change.php';

/**
 * --probe 真库只读核验：物理身份、结构摘要、总字节与分区汇总都要和服务端事实一致。
 * 需要 SAND_TEST_DB_URL；只建删 sand_tool_probe_oc 小表，不执行候选 DDL。
 */
final class OnlineChangeProbeTest extends TestCase
{
    private static ?string $url = null;

    private string $dir = '';

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::$url = is_string($url) && $url !== '' ? $url : null;
    }

    protected function setUp(): void
    {
        if (self::$url === null) {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向临时 PostgreSQL 或 MySQL 8.4');
        }
        $this->dir = sys_get_temp_dir() . '/online_change_probe_' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o700, true);
    }

    protected function tearDown(): void
    {
        $pdo = $this->pdo();
        if ($pdo instanceof PDO) {
            $pdo->exec('DROP TABLE IF EXISTS sand_tool_probe_oc');
        }
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    private function pdo(): ?PDO
    {
        if (self::$url === null) {
            return null;
        }
        $parts = parse_url(self::$url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'], $parts['path'])) {
            return null;
        }
        $db = trim((string) $parts['path'], '/');
        $dsn = $parts['scheme'] === 'pgsql'
            ? 'pgsql:host=' . $parts['host'] . ';port=' . ($parts['port'] ?? 5432) . ';dbname=' . $db
            : 'mysql:host=' . $parts['host'] . ';port=' . ($parts['port'] ?? 3306) . ';dbname=' . $db . ';charset=utf8mb4';
        try {
            return new PDO($dsn, (string) ($parts['user'] ?? ''), isset($parts['pass']) ? rawurldecode((string) $parts['pass']) : '', [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array{PDO,string} */
    private function fixture(): array
    {
        $pdo = $this->pdo();
        if (!$pdo instanceof PDO || self::$url === null) {
            self::fail('无法连接 SAND_TEST_DB_URL');
        }
        $parts = parse_url(self::$url);
        self::assertIsArray($parts);
        $dialect = ($parts['scheme'] ?? '') === 'pgsql' ? 'pgsql' : 'mysql';
        $pdo->exec('DROP TABLE IF EXISTS sand_tool_probe_oc');
        if ($dialect === 'pgsql') {
            $pdo->exec('CREATE TABLE sand_tool_probe_oc (id bigint NOT NULL PRIMARY KEY, note varchar(128) NULL)');
        } else {
            $pdo->exec('CREATE TABLE sand_tool_probe_oc (id bigint NOT NULL PRIMARY KEY, note varchar(128) NULL) ENGINE=InnoDB');
        }

        return [$pdo, $dialect];
    }

    /**
     * @param array<string,mixed> $changeOverride
     * @return list<array<string,mixed>>
     */
    private function check(array $changeOverride = [], string $identityOverride = '', string $digestOverride = ''): array
    {
        [$pdo, $dialect] = $this->fixture();
        $identity = ocServerIdentity($pdo, $dialect);
        $digest = ocStructureDigest($pdo, $dialect);
        $stats = ocCatalogStats($pdo, $dialect, 'sand_tool_probe_oc');
        self::assertIsString($identity);
        self::assertIsString($digest);
        self::assertIsArray($stats);
        $sql = 'ALTER TABLE sand_tool_probe_oc ADD COLUMN probe_note varchar(128) NULL;';
        $change = [
            'table' => 'sand_tool_probe_oc',
            'operation' => 'add_column',
            'row_estimate' => 0,
            'table_bytes' => $stats['table_bytes'],
            'index_bytes' => $stats['index_bytes'],
            'statistics_source' => 'catalog',
            'partitioned' => ($stats['partition_total_bytes'] ?? 0) > 0,
            'partition_total_bytes' => $stats['partition_total_bytes'],
            // 自陈核验字段故意为 false：probe 必须查服务端事实，不得信这些布尔值
            'privileges_verified' => false,
            'target_verified' => false,
            'object_matches_baseline' => false,
        ];
        foreach ($changeOverride as $key => $value) {
            $change[$key] = $value;
        }
        $plan = [
            'plan_version' => 1,
            'environment' => 'test',
            'database' => [
                'dialect' => $dialect,
                'identity' => $identityOverride !== '' ? $identityOverride : $identity,
                'structure_sha256' => $digestOverride !== '' ? $digestOverride : $digest,
                'baseline_structure_sha256' => $digestOverride !== '' ? $digestOverride : $digest,
            ],
            'target' => ['identity' => $identityOverride !== '' ? $identityOverride : $identity],
            'recovery_point' => ['id' => 'probe-test', 'captured_at' => '2026-12-08T00:00:00+00:00'],
            'candidate' => ['sha256' => hash('sha256', $sql), 'sql' => $sql],
            'changes' => [$change],
        ];
        $path = $this->dir . '/plan.json';
        file_put_contents($path, json_encode($plan, JSON_UNESCAPED_SLASHES));

        /** @var list<array<string,mixed>> $issues */
        $issues = ocCheckPlan($path, true);

        return $issues;
    }

    /**
     * @param list<array<string,mixed>> $issues
     * @return list<string>
     */
    private function reasons(array $issues): array
    {
        return array_values(array_unique(array_map(
            static fn(array $issue): string => is_string($issue['reason'] ?? null) ? $issue['reason'] : '',
            $issues,
        )));
    }

    public function testProbePassesOnlyWhenServerFactsMatch(): void
    {
        self::assertSame([], $this->check());
    }

    public function testProbeRejectsAnyUnprovenOrMismatchedFact(): void
    {
        self::assertContains('TARGET_IDENTITY_MISMATCH', $this->reasons($this->check(identityOverride: 'mysql:wrong')));
        self::assertContains('STRUCTURE_DIGEST_MISMATCH', $this->reasons($this->check(digestOverride: str_repeat('0', 64))));
        self::assertContains('SIZE_ACTUAL_MISMATCH', $this->reasons($this->check(['table_bytes' => 1])));
        self::assertContains('PARTITION_SIZE_MISMATCH', $this->reasons($this->check(['partition_total_bytes' => 12345])));
        self::assertContains('ROW_LIMIT_EXCEEDED', $this->reasons($this->check(['row_estimate' => OC_ROW_LIMIT + 1])));
        self::assertContains('BYTE_LIMIT_EXCEEDED', $this->reasons($this->check(['table_bytes' => OC_BYTE_LIMIT + 1, 'index_bytes' => 0])));
        self::assertContains(
            'BYTE_LIMIT_EXCEEDED',
            $this->reasons($this->check(['partitioned' => true, 'partition_total_bytes' => OC_BYTE_LIMIT + 1])),
            '分区真实容量越过阈值时门禁必须明确拒绝',
        );
    }

    public function testCatalogStatsIncludesRealPartitionsAndPostgresToast(): void
    {
        [$pdo, $dialect] = $this->fixture();
        $partTable = 'sand_tool_probe_part';
        $toastTable = 'sand_tool_probe_toast';
        try {
            $pdo->exec('DROP TABLE IF EXISTS ' . $partTable);
            $pdo->exec('DROP TABLE IF EXISTS ' . $toastTable);
            if ($dialect === 'pgsql') {
                $pdo->exec('CREATE TABLE ' . $partTable . ' (id bigint NOT NULL, bucket int NOT NULL, payload text) PARTITION BY RANGE (bucket)');
                $pdo->exec('CREATE TABLE ' . $partTable . '_p1 PARTITION OF ' . $partTable . ' FOR VALUES FROM (0) TO (100)');
                $pdo->exec('INSERT INTO ' . $partTable . " VALUES (1, 10, repeat('a', 4096))");
                $partStats = ocCatalogStats($pdo, $dialect, $partTable);
                self::assertIsArray($partStats);
                self::assertGreaterThan(0, (int) ($partStats['partition_total_bytes'] ?? 0));

                // 普通表写入大字段触发真实 TOAST，table_bytes 必须大于仅主堆的 pg_relation_size
                $pdo->exec('CREATE TABLE ' . $toastTable . ' (id bigint PRIMARY KEY, body text NOT NULL)');
                $pdo->exec('ALTER TABLE ' . $toastTable . ' ALTER COLUMN body SET STORAGE EXTERNAL');
                $stmt = $pdo->prepare('INSERT INTO ' . $toastTable . ' (id, body) VALUES (:id, :body)');
                $blob = str_repeat('x', 32768);
                for ($i = 1; $i <= 4; $i++) {
                    $stmt->execute(['id' => $i, 'body' => $blob]);
                }
                $toastStats = ocCatalogStats($pdo, $dialect, $toastTable);
                self::assertIsArray($toastStats);
                $heapStmt = $pdo->query("SELECT pg_relation_size('{$toastTable}'::regclass)");
                self::assertInstanceOf(\PDOStatement::class, $heapStmt);
                $heapOnly = (int) $heapStmt->fetchColumn();
                self::assertGreaterThan($heapOnly, (int) ($toastStats['table_bytes'] ?? 0), 'PG 普通表容量必须计全 TOAST');
            } else {
                $pdo->exec(
                    'CREATE TABLE ' . $partTable . ' (id bigint NOT NULL, bucket int NOT NULL, payload varchar(255),'
                    . ' PRIMARY KEY (id, bucket)) ENGINE=InnoDB'
                    . ' PARTITION BY RANGE (bucket) (PARTITION p0 VALUES LESS THAN (100), PARTITION p1 VALUES LESS THAN MAXVALUE)'
                );
                $pdo->exec('INSERT INTO ' . $partTable . " VALUES (1, 10, 'hello')");
                $partStats = ocCatalogStats($pdo, $dialect, $partTable);
                self::assertIsArray($partStats);
                self::assertGreaterThan(0, (int) ($partStats['partition_total_bytes'] ?? 0));
            }
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS ' . $partTable);
            $pdo->exec('DROP TABLE IF EXISTS ' . $toastTable);
        }
    }
}
