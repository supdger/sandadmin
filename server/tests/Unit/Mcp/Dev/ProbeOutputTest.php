<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Tests\Unit\Mcp\Dev;

use App\Mcp\Dev\ConventionInspector;
use App\Mcp\Dev\ProjectInspector;
use App\Mcp\Dev\SchemaInspector;
use PHPUnit\Framework\TestCase;

/** 只读探针输出。 */
final class ProbeOutputTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryDirectories = [];

    /** @var array<string, array{process: string|false, env_exists: bool, env_value: mixed, server_exists: bool, server_value: mixed}> */
    private array $environmentBackup = [];

    protected function tearDown(): void
    {
        $this->restoreEnvironment();
        foreach ($this->temporaryDirectories as $directory) {
            $this->removeDirectory($directory);
        }
        $this->temporaryDirectories = [];
    }

    public function testProjectProbeReturnsDirectoriesModulesAndRoutes(): void
    {
        $root = dirname(__DIR__, 5);
        $result = (new ProjectInspector($root))->inspect();
        $directoryStandard = $this->arrayAt($result, 'directory_standard');
        $modules = $this->arrayAt($result, 'modules');
        $routes = $this->arrayAt($result, 'routes');
        $database = $this->arrayAt($result, 'database');

        self::assertSame('server/', $directoryStandard['backend'] ?? null);
        $plugins = $modules['plugins'] ?? null;
        self::assertIsArray($plugins);
        self::assertContains('sandadmin', $plugins);
        self::assertGreaterThan(0, $routes['count'] ?? 0);
        self::assertSame('server/plugin/sandadmin/config/route.generated.php', $routes['source'] ?? null);
        self::assertIsString($database['configured_type'] ?? null);
    }

    public function testSchemaProbeReadsMigrationsWithoutSqlExecution(): void
    {
        $root = dirname(__DIR__, 5);
        $result = (new SchemaInspector($root))->inspect();
        $dialects = $this->arrayAt($result, 'dialects');
        $postgres = $this->arrayAt($dialects, 'postgres');
        $tables = $this->arrayAt($postgres, 'tables');

        self::assertSame(true, $postgres['exists'] ?? null);
        self::assertGreaterThan(0, $postgres['migration_count'] ?? 0);
        self::assertGreaterThanOrEqual(54, $postgres['table_count'] ?? 0);
        self::assertArrayHasKey('sand_system_user', $tables);
        self::assertArrayHasKey('sand_system_metric_sample', $tables);

        $dictType = $this->arrayAt($tables, 'sand_system_dict_type');
        $dictColumns = $dictType['columns'] ?? null;
        self::assertIsArray($dictColumns);
        self::assertContains('extension_key', $dictColumns);

        $metric = $this->arrayAt($tables, 'sand_system_metric_sample');
        $metricColumns = $metric['columns'] ?? null;
        self::assertIsArray($metricColumns);
        self::assertContains('collected_time', $metricColumns);
        self::assertContains('cpu_cores', $metricColumns);
        self::assertNotContains('sample_time', $metricColumns);
        self::assertNotContains('cpu_percent', $metricColumns);

        $setting = $this->arrayAt($tables, 'sand_system_setting');
        self::assertSame(['key', 'value', 'group_code', 'create_time', 'update_time'], $setting['columns'] ?? null);

        $mysql = $this->arrayAt($dialects, 'mysql');
        $mysqlTables = $this->arrayAt($mysql, 'tables');
        self::assertGreaterThanOrEqual(54, $mysql['table_count'] ?? 0);
        self::assertArrayHasKey('sand_system_user', $mysqlTables);
        self::assertArrayHasKey('sand_ai_confirmation', $mysqlTables);

        $coreTables = [
            'sand_system_user',
            'sand_system_dept',
            'sand_system_post',
            'sand_system_role',
            'sand_system_user_role',
            'sand_system_role_dept',
            'sand_system_role_permission',
            'sand_system_menu_override',
            'sand_system_menu_custom',
            'sand_system_setting',
        ];
        foreach ($coreTables as $coreTable) {
            self::assertArrayHasKey($coreTable, $tables);
            self::assertArrayHasKey($coreTable, $mysqlTables);
        }
        self::assertSame(array_keys($tables), array_keys($mysqlTables));
        foreach ($tables as $table => $postgresTable) {
            self::assertIsArray($postgresTable);
            $postgresColumns = $postgresTable['columns'] ?? null;
            self::assertIsArray($postgresColumns);
            $mysqlTable = $mysqlTables[$table] ?? null;
            self::assertIsArray($mysqlTable);
            self::assertSame($postgresColumns, $mysqlTable['columns'] ?? null, $table);
            foreach (['CREATE', 'ON', 'KEY', 'INDEX', 'CONSTRAINT', 'PRIMARY', 'FOREIGN', 'UNIQUE', 'CHECK'] as $keyword) {
                self::assertNotContains($keyword, $postgresColumns, $table);
            }
        }
        $role = $this->arrayAt($mysqlTables, 'sand_system_role');
        self::assertSame(
            ['id', 'name', 'code', 'remark', 'data_scope', 'is_system', 'is_super', 'status', 'authz_version', 'create_time', 'update_time', 'created_by', 'updated_by'],
            $role['columns'] ?? null,
        );

        $mysqlSetting = $this->arrayAt($mysqlTables, 'sand_system_setting');
        self::assertSame(['key', 'value', 'group_code', 'create_time', 'update_time'], $mysqlSetting['columns'] ?? null);
        $mysqlMetric = $this->arrayAt($mysqlTables, 'sand_system_metric_sample');
        self::assertSame($metricColumns, $mysqlMetric['columns'] ?? null);

        $note = $result['note'] ?? null;
        self::assertIsString($note);
        self::assertStringContainsString('不执行 SQL', $note);
    }

    public function testSchemaProbeParsesMysqlTableOptionsWithoutTreatingIndexesAsColumns(): void
    {
        $root = $this->temporaryDirectory();
        $migrationDirectory = $root . '/server/plugin/sandadmin/database/migrations/mysql';
        mkdir($migrationDirectory, 0775, true);
        file_put_contents($migrationDirectory . '/0001_probe_fixture.sql', <<<'SQL'
CREATE TABLE sandbox_demo (
    id bigint NOT NULL AUTO_INCREMENT,
    `key` varchar(64) NOT NULL,
    name varchar(64) NOT NULL,
    CONSTRAINT pk_sandbox_demo PRIMARY KEY (id),
    KEY ix_sandbox_demo_key (`key`),
    INDEX ix_sandbox_demo_name USING BTREE (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='带表选项的探针夹具';
CREATE INDEX ix_sandbox_demo_outer ON sandbox_demo (name);
SQL);

        $result = (new SchemaInspector($root))->inspect();
        $dialects = $this->arrayAt($result, 'dialects');
        $mysql = $this->arrayAt($dialects, 'mysql');
        $tables = $this->arrayAt($mysql, 'tables');
        $table = $this->arrayAt($tables, 'sandbox_demo');

        self::assertSame(['id', 'key', 'name'], $table['columns'] ?? null);
    }

    public function testProjectProbeReadsDatabaseShapeFromDotEnvWithoutValues(): void
    {
        $this->isolateEnvironment(['DB_TYPE', 'DB_URL', 'DB_READ_HOST', 'DB_MIGRATION_URL', 'DB_MIGRATION_USER', 'DATABASE_KIND', 'DATABASE_URL']);
        $root = $this->temporaryDirectory();
        mkdir($root . '/server', 0775, true);
        file_put_contents($root . '/server/.env', "DB_TYPE = mysql\nDB_READ_HOST = replica.invalid\nDB_MIGRATION_USER = migration_user\n");

        $database = $this->arrayAt((new ProjectInspector($root))->inspect(), 'database');
        self::assertSame('mysql', $database['configured_type'] ?? null);
        self::assertSame('DB_TYPE', $database['type_source'] ?? null);
        self::assertSame(true, $database['read_replica_registered'] ?? null);
        self::assertSame(true, $database['migration_connection_registered'] ?? null);

        file_put_contents($root . '/server/.env', "DB_URL = postgresql://user:secret@db.invalid/example\n");
        $urlDatabase = $this->arrayAt((new ProjectInspector($root))->inspect(), 'database');
        self::assertSame('pgsql', $urlDatabase['configured_type'] ?? null);
        self::assertSame('DB_URL', $urlDatabase['type_source'] ?? null);
        self::assertSame(false, $urlDatabase['read_replica_registered'] ?? null);

        file_put_contents($root . '/server/.env', "DATABASE_KIND = mysql\nDB_TYPE = pgsql\nDB_TYPE = \${DATABASE_KIND}\n");
        $referencedDatabase = $this->arrayAt((new ProjectInspector($root))->inspect(), 'database');
        self::assertSame('mysql', $referencedDatabase['configured_type'] ?? null);
        self::assertSame('DB_TYPE', $referencedDatabase['type_source'] ?? null);

        file_put_contents($root . '/server/.env', "DATABASE_URL = mysql://user:secret@db.invalid/example\nDB_URL = \${DATABASE_URL}\n");
        $referencedUrlDatabase = $this->arrayAt((new ProjectInspector($root))->inspect(), 'database');
        self::assertSame('mysql', $referencedUrlDatabase['configured_type'] ?? null);
        self::assertSame('DB_URL', $referencedUrlDatabase['type_source'] ?? null);

        putenv('DATABASE_KIND=mysql');
        file_put_contents($root . '/server/.env', "DB_TYPE = \${DATABASE_KIND}\n");
        $processReferencedDatabase = $this->arrayAt((new ProjectInspector($root))->inspect(), 'database');
        self::assertSame('mysql', $processReferencedDatabase['configured_type'] ?? null);
    }

    public function testConventionProbeReturnsBoundaryRules(): void
    {
        $root = dirname(__DIR__, 5);
        $result = (new ConventionInspector($root))->inspect();
        $permissions = $this->arrayAt($result, 'permission_codes');
        $boundary = $this->arrayAt($result, 'generated_vs_manual');

        self::assertSame('<域>:<资源>:<动作>', $permissions['shape'] ?? null);
        $hardRule = $boundary['hard_rule'] ?? null;
        self::assertIsString($hardRule);
        self::assertStringContainsString('严禁手改生成区', $hardRule);
    }

    public function testDatabaseTypeOnlyReturnsFixedEnumsWithoutCredentials(): void
    {
        $this->isolateEnvironment(['DB_TYPE', 'DB_URL', 'DB_PASSWORD', 'DB_READ_HOST', 'DB_MIGRATION_URL', 'DB_MIGRATION_USER']);
        $root = $this->temporaryDirectory();
        mkdir($root . '/server', 0775, true);
        $credential = 'fake-db-password-for-no-leak-assertion';
        $cases = [
            'DB_TYPE = ' . $credential => 'unknown',
            'DB_TYPE = mysql://user:' . $credential . '@db.invalid/example' => 'unknown',
            "DB_PASSWORD = {$credential}\nDB_TYPE = \${DB_PASSWORD}" => 'unknown',
            'DB_URL = ' . $credential . '://user:password@db.invalid/example' => 'unknown',
            'DB_TYPE = PDO-MYSQL' => 'mysql',
            'DB_TYPE = PostgreSQL' => 'pgsql',
            '' => 'pgsql',
        ];
        foreach ($cases as $environment => $expected) {
            file_put_contents($root . '/server/.env', $environment . "\n");
            $result = (new ProjectInspector($root))->inspect();
            $database = $this->arrayAt($result, 'database');
            self::assertSame($expected, $database['configured_type'] ?? null);
            self::assertStringNotContainsString($credential, json_encode($result, JSON_THROW_ON_ERROR));
        }
    }

    /** @param list<string> $keys */
    private function isolateEnvironment(array $keys): void
    {
        foreach ($keys as $key) {
            if (!isset($this->environmentBackup[$key])) {
                $this->environmentBackup[$key] = [
                    'process' => getenv($key),
                    'env_exists' => array_key_exists($key, $_ENV),
                    'env_value' => $_ENV[$key] ?? null,
                    'server_exists' => array_key_exists($key, $_SERVER),
                    'server_value' => $_SERVER[$key] ?? null,
                ];
            }
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        }
    }

    private function restoreEnvironment(): void
    {
        foreach ($this->environmentBackup as $key => $backup) {
            if (is_string($backup['process'])) {
                putenv($key . '=' . $backup['process']);
            } else {
                putenv($key);
            }
            if ($backup['env_exists']) {
                $_ENV[$key] = $backup['env_value'];
            } else {
                unset($_ENV[$key]);
            }
            if ($backup['server_exists']) {
                $_SERVER[$key] = $backup['server_value'];
            } else {
                unset($_SERVER[$key]);
            }
        }
        $this->environmentBackup = [];
    }

    private function temporaryDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/sand-dev-probe-test-' . bin2hex(random_bytes(6));
        mkdir($directory, 0775, true);
        $this->temporaryDirectories[] = $directory;

        return $directory;
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if ($item instanceof \SplFileInfo) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
        }
        rmdir($directory);
    }

    /**
     * @param array<string, mixed> $source
     *
     * @return array<string, mixed>
     */
    private function arrayAt(array $source, string $key): array
    {
        $value = $source[$key] ?? null;
        if (!is_array($value)) {
            self::fail($key . ' 应是数组');
        }
        $object = [];
        foreach ($value as $childKey => $childValue) {
            if (!is_string($childKey)) {
                self::fail($key . ' 含非字符串键');
            }
            $object[$childKey] = $childValue;
        }

        return $object;
    }
}
