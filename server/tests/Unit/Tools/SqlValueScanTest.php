<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Sandadmin\Tests\Security\SqlValueScan;

require_once dirname(__DIR__, 2) . '/security/SqlValueScan.php';

/** SQL 调用点直接拼值扫描的合同测试；真实树断言就是它接入门禁的入口。 */
final class SqlValueScanTest extends TestCase
{
    private SqlValueScan $scan;

    protected function setUp(): void
    {
        $this->scan = new SqlValueScan();
    }

    /** @return list<array{file:string,line:int,rule:string,call:string}> */
    private function hits(string $code): array
    {
        $result = $this->scan->scanSource("<?php\n" . $code, 'fixture.php');
        self::assertSame([], $result['errors']);
        return $result['hits'];
    }

    public function testPdoQuotedConcatenatedValueIsFlagged(): void
    {
        $hits = $this->hits(<<<'CODE'
            final class Demo {
                public function run(\PDO $pdo, string $name): void {
                    $pdo->prepare('SELECT * FROM users WHERE name = \'' . $name . '\'');
                }
            }
            CODE);
        self::assertCount(1, $hits);
        self::assertSame('quoted-dynamic-value', $hits[0]['rule']);
        self::assertSame('pdo', $hits[0]['call']);
    }

    public function testDbalInterpolatedHeredocValueIsFlagged(): void
    {
        $hits = $this->hits(<<<'CODE'
            use Doctrine\DBAL\Connection;
            final class Demo {
                public function run(Connection $connection, string $name): void {
                    $connection->executeQuery(<<<SQL
                        SELECT * FROM users WHERE name = '{$name}'
                        SQL);
                }
            }
            CODE);
        self::assertCount(1, $hits);
        self::assertSame('quoted-dynamic-value', $hits[0]['rule']);
        self::assertSame('dbal', $hits[0]['call']);
    }


    public function testAliasedPromotedAndDeclaredPropertyTypesAreRecognized(): void
    {
        $hits = $this->hits(<<<'CODE'
            use Doctrine\DBAL\Connection as DatabaseConnection;
            final class Demo {
                private readonly \PDO $pdo;
                public function __construct(private readonly DatabaseConnection $connection) {}
                public function run(string $name): void {
                    $this->connection->executeQuery('SELECT * FROM users WHERE name = \'' . $name . '\'');
                    $this->pdo->prepare('SELECT * FROM users WHERE name = \'' . $name . '\'');
                }
            }
            CODE);
        self::assertCount(2, $hits);
        self::assertSame(['dbal', 'pdo'], array_map(static fn (array $hit): string => $hit['call'], $hits));
    }


    public function testNamedSqlArgumentsAreInspected(): void
    {
        $hits = $this->hits(<<<'CODE'
            use Doctrine\DBAL\Connection;
            final class Demo {
                public function run(\PDO $pdo, Connection $connection, string $name): void {
                    $pdo->prepare(query: 'SELECT * FROM users WHERE name = \'' . $name . '\'');
                    $connection->executeQuery(sql: 'SELECT * FROM users WHERE name = \'' . $name . '\'');
                }
            }
            CODE);
        self::assertCount(2, $hits);
    }

    public function testRawInputInUnquotedComparisonIsFlagged(): void
    {
        $hits = $this->hits(<<<'CODE'
            use Doctrine\DBAL\Connection;
            final class Demo {
                public function run(Connection $connection): void {
                    $connection->executeQuery('SELECT * FROM users WHERE id = ' . $_GET['id']);
                }
            }
            CODE);
        self::assertCount(1, $hits);
        self::assertSame('raw-input-comparison', $hits[0]['rule']);
    }

    public function testMixedBoundAndPastedValuesStillFlagged(): void
    {
        $hits = $this->hits(<<<'CODE'
            final class Demo {
                public function __construct(private readonly \PDO $pdo) {}
                public function run(string $name): void {
                    $this->pdo->prepare(
                        'SELECT * FROM users WHERE id = :id AND name = \'' . $name . '\'',
                    );
                }
            }
            CODE);
        self::assertCount(1, $hits);
    }

    public function testBoundParametersAndConstantsAreAllowed(): void
    {
        $hits = $this->hits(<<<'CODE'
            use Doctrine\DBAL\Connection;
            final class Demo {
                private const TABLE = 'users';
                public function __construct(private readonly Connection $connection) {}
                public function run(string $name, int $id): void {
                    $this->connection->executeQuery(
                        'SELECT * FROM ' . self::TABLE . ' WHERE id = :id AND name = :name',
                        ['id' => $id, 'name' => $name],
                    );
                    $this->connection->executeStatement('UPDATE users SET name = ? WHERE id = ?', [$name, $id]);
                }
            }
            CODE);
        self::assertSame([], $hits);
    }

    public function testClosedSetOrderFragmentIsOutOfScopeNotViolation(): void
    {
        $hits = $this->hits(<<<'CODE'
            use Doctrine\DBAL\Connection;
            final class Demo {
                public function run(Connection $connection, string $nullsFirst): void {
                    $connection->executeQuery("SELECT * FROM dept ORDER BY name {$nullsFirst}");
                }
            }
            CODE);
        self::assertSame([], $hits);
    }

    public function testNonDatabaseQueryAndDiagnosticTextAreIgnored(): void
    {
        $hits = $this->hits(<<<'CODE'
            final class Demo {
                public function query(string $sql): void {}
                public function run(string $name): void {
                    $this->query('SELECT * FROM users WHERE name = \'' . $name . '\'');
                    $message = "残留锁诊断：SELECT IS_USED_LOCK('{$name}')";
                }
            }
            CODE);
        self::assertSame([], $hits);
    }

    public function testPlaceholderListAndNonSqlConcatenationAreAllowed(): void
    {
        $hits = $this->hits(<<<'CODE'
            final class Demo {
                public function run(\PDO $pdo, string $safe): void {
                    $pdo->prepare('SELECT * FROM users WHERE id IN (' . implode(',', ['?','?']) . ')');
                    $safe = "'" . $safe;
                    $header = 'SELECT ' . $safe;
                }
            }
            CODE);
        self::assertSame([], $hits);
    }

    public function testClosureParameterTypeIsRecognized(): void
    {
        $hits = $this->hits(<<<'CODE'
            use Doctrine\DBAL\Connection;
            final class Demo {
                public function run(string $name): void {
                    $fn = function (Connection $connection) use ($name): void {
                        $connection->executeQuery('SELECT * FROM users WHERE name = \'' . $name . '\'');
                    };
                }
            }
            CODE);
        self::assertCount(1, $hits);
    }

    public function testRealRepositoryHasNoViolations(): void
    {
        $server = dirname(__DIR__, 3);
        $result = $this->scan->scanDirectory($server . '/src');
        self::assertSame([], $result['errors']);
        self::assertGreaterThan(100, $result['stats']['files']);
        self::assertGreaterThan(0, $result['stats']['pdo_calls'] + $result['stats']['dbal_calls']);
        self::assertGreaterThan(0, $result['stats']['sql_arguments']);
        self::assertSame([], $result['hits']);
    }

    public function testMissingRootAndBrokenPhpAreErrorsNotSilentPass(): void
    {
        $missing = $this->scan->scanDirectory(sys_get_temp_dir() . '/sql-value-scan-missing');
        self::assertNotSame([], $missing['errors']);
        $broken = $this->scan->scanSource("<?php\nfinal class Broken {", 'broken.php');
        self::assertNotSame([], $broken['errors']);
    }
}
