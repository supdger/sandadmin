<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tests\Emit;

use PDO;
use PHPUnit\Framework\TestCase;
use Sandadmin\CrudMcp\Emit\MigrationEmitter;
use Sandadmin\CrudMcp\Plan\SpecNormalizer;

final class MigrationEmitterDatabaseTest extends TestCase
{
    private const TABLE = 'sand_system_crud_probe';

    public function testRequiredExtensionMigrationOnPostgres15(): void
    {
        $this->assertPostgres($this->envUrl('CRUD_MCP_PG15_URL'), '15');
    }

    public function testRequiredExtensionMigrationOnPostgres17(): void
    {
        $this->assertPostgres($this->envUrl('CRUD_MCP_PG17_URL'), '17');
    }

    public function testRequiredExtensionMigrationOnMysql84(): void
    {
        $url = $this->envUrl('CRUD_MCP_MYSQL_URL');
        if ($url === null) {
            self::markTestSkipped('未提供 CRUD_MCP_MYSQL_URL 测试库');
        }
        $pdo = $this->pdoFromUrl($url);
        $this->prepare($pdo, 'mysql');
        $sql = $this->migration();
        try {
            $this->execute($sql['mysql_up'], $pdo);
            $row = $this->row($pdo, 'SELECT sort FROM ' . self::TABLE . ' WHERE id = 1');
            self::assertSame('0', $this->text($row['sort'] ?? null));
            $column = $this->row(
                $pdo,
                "SELECT is_nullable, column_default FROM information_schema.columns WHERE table_name = '" . self::TABLE . "' AND column_name = 'sort'",
            );
            self::assertSame('NO', $column['is_nullable']);
            self::assertNotNull($column['column_default']);
            $this->execute($sql['mysql_down'], $pdo);
            $gone = $this->scalar(
                $pdo,
                "SELECT COUNT(*) FROM information_schema.columns WHERE table_name = '" . self::TABLE . "' AND column_name = 'sort'",
            );
            self::assertSame('0', $gone);
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS ' . self::TABLE);
        }
    }

    private function assertPostgres(?string $url, string $version): void
    {
        if ($url === null) {
            self::markTestSkipped('未提供 PostgreSQL ' . $version . ' 测试库');
        }
        $pdo = $this->pdoFromUrl($url);
        $this->prepare($pdo, 'pg');
        $sql = $this->migration();
        try {
            $this->execute($sql['pg_up'], $pdo);
            $row = $this->row($pdo, 'SELECT sort FROM ' . self::TABLE . ' WHERE id = 1');
            self::assertSame('0', $this->text($row['sort'] ?? null));
            $column = $this->row(
                $pdo,
                "SELECT is_nullable, column_default FROM information_schema.columns WHERE table_name = '" . self::TABLE . "' AND column_name = 'sort'",
            );
            self::assertSame('NO', $column['is_nullable']);
            self::assertSame('0', $column['column_default']);
            $this->execute($sql['pg_down'], $pdo);
            $gone = $this->scalar(
                $pdo,
                "SELECT COUNT(*) FROM information_schema.columns WHERE table_name = '" . self::TABLE . "' AND column_name = 'sort'",
            );
            self::assertSame('0', $gone);
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS ' . self::TABLE);
        }
    }

    /**
     * @return array<string, string>
     */
    private function migration(): array
    {
        $spec = new SpecNormalizer()->normalize([
            'module' => 'system',
            'resource' => 'crud_probe',
            'fields' => [
                ['name' => 'name', 'type' => 'string'],
                ['name' => 'sort', 'type' => 'integer', 'default' => 0],
            ],
        ])->toArray();

        return new MigrationEmitter()->extend($spec, 2, ['sort']);
    }

    private function prepare(PDO $pdo, string $dialect): void
    {
        $pdo->exec('DROP TABLE IF EXISTS ' . self::TABLE);
        if ($dialect === 'pg') {
            $pdo->exec('CREATE TABLE ' . self::TABLE . ' (id integer PRIMARY KEY, name varchar(255) NOT NULL)');
        } else {
            $pdo->exec('CREATE TABLE ' . self::TABLE . ' (id int unsigned PRIMARY KEY AUTO_INCREMENT, name varchar(255) NOT NULL)');
        }
        $pdo->exec("INSERT INTO " . self::TABLE . " (id, name) VALUES (1, 'existing')");
    }

    private function execute(string $sql, PDO $pdo): void
    {
        foreach (explode(";\n", $sql) as $statement) {
            $statement = trim($statement);
            if ($statement !== '') {
                $pdo->exec($statement);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function row(PDO $pdo, string $sql): array
    {
        $statement = $pdo->query($sql);
        self::assertInstanceOf(\PDOStatement::class, $statement);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return array_change_key_case($row, CASE_LOWER);
    }

    private function scalar(PDO $pdo, string $sql): string
    {
        $statement = $pdo->query($sql);
        self::assertInstanceOf(\PDOStatement::class, $statement);

        return $this->text($statement->fetchColumn());
    }

    private function text(mixed $value): string
    {
        self::assertTrue(is_scalar($value));

        return (string) $value;
    }

    private function envUrl(string $name): ?string
    {
        $value = getenv($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function pdoFromUrl(string $url): PDO
    {
        $parts = parse_url($url);
        self::assertIsArray($parts);
        $scheme = $parts['scheme'] ?? '';
        $host = $parts['host'] ?? '';
        $port = $parts['port'] ?? null;
        $path = $parts['path'] ?? '';
        $user = $parts['user'] ?? '';
        $pass = $parts['pass'] ?? '';
        self::assertContains($scheme, ['pgsql', 'mysql']);
        self::assertNotSame('', $host);
        self::assertNotSame('', $path);
        $database = ltrim((string) $path, '/');
        $dsn = $scheme . ':host=' . $host . ';dbname=' . $database;
        if (is_int($port)) {
            $dsn .= ';port=' . $port;
        }

        return new PDO($dsn, (string) $user, (string) $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }
}
