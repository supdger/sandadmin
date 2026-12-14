<?php

declare(strict_types=1);

namespace Sandadmin\PluginScaffold\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sandadmin\PluginScaffold\PluginChecker;
use Sandadmin\PluginScaffold\PluginDefinition;
use Sandadmin\PluginScaffold\PluginScaffolder;

final class PluginCheckerTest extends TestCase
{
    /** @var list<string> */
    private array $testDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->testDirs as $dir) {
            $this->removeTree($dir);
        }
        $this->testDirs = [];
        parent::tearDown();
    }

    public function testFindsMissingDownMigration(): void
    {
        $root = $this->makePlugin();
        unlink($root . '/migrations/0001_create_record.down.sql');
        $problems = (new PluginChecker())->check($root);

        self::assertContains('PostgreSQL 迁移缺少成对 down：0001_create_record.sql', $problems);
    }

    public function testFindsOrphanDownMigration(): void
    {
        $root = $this->makePlugin();
        unlink($root . '/migrations/0001_create_record.sql');
        $problems = (new PluginChecker())->check($root);

        self::assertContains('PostgreSQL 回退迁移缺少成对 up：0001_create_record.down.sql', $problems);
    }

    public function testFindsStaleManifestMigrationSequence(): void
    {
        $root = $this->makePlugin();
        foreach ([$root . '/migrations', $root . '/migrations/mysql'] as $dir) {
            rename($dir . '/0001_create_record.sql', $dir . '/0002_create_record.sql');
            rename($dir . '/0001_create_record.down.sql', $dir . '/0002_create_record.down.sql');
        }
        $problems = (new PluginChecker())->check($root);

        self::assertContains('manifest.migrations.sequence 与 PostgreSQL 迁移文件不一致', $problems);
        self::assertContains('manifest.migrations.sequence 与 MySQL 迁移文件不一致', $problems);
    }

    public function testFindsObjectMigrationSequence(): void
    {
        $root = $this->makePlugin();
        foreach ([$root . '/manifest.json', $root . '/plugin.json'] as $file) {
            $text = (string) file_get_contents($file);
            $text = preg_replace(
                '/"sequence":\s*\[\s*"0001_create_record"\s*\]/s',
                '"sequence":{"0":"0001_create_record"}',
                $text,
            );
            self::assertIsString($text);
            file_put_contents($file, $text);
        }
        $problems = (new PluginChecker())->check($root);

        self::assertContains('manifest.migrations.sequence 必须是非空 JSON 数组', $problems);
    }

    public function testFindsObjectDatabases(): void
    {
        $root = $this->makePlugin();
        foreach ([$root . '/manifest.json', $root . '/plugin.json'] as $file) {
            $text = (string) file_get_contents($file);
            $text = str_replace('"databases": ["mysql","pgsql"],', '"databases": {"0":"mysql","1":"pgsql"},', $text);
            file_put_contents($file, $text);
        }
        $problems = (new PluginChecker())->check($root);

        self::assertContains('manifest.databases 必须同时声明 pgsql 与 mysql', $problems);
    }

    public function testFindsMissingOrgIndex(): void
    {
        $root = $this->makePlugin();
        $file = $root . '/migrations/0001_create_record.sql';
        $sql = (string) file_get_contents($file);
        $sql = str_replace('ix_sand_oa_record_org_id', 'ix_sand_oa_record_scope', $sql);
        file_put_contents($file, $sql);
        $problems = (new PluginChecker())->check($root);

        self::assertContains('PostgreSQL 迁移缺少 org_id 索引：0001_create_record.sql', $problems);
    }

    public function testChecksUnloggedCreateTable(): void
    {
        $root = $this->makePlugin();
        $file = $root . '/migrations/0001_create_record.sql';
        $sql = (string) file_get_contents($file);
        $sql = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE UNLOGGED TABLE IF NOT EXISTS', $sql);
        $sql = str_replace('ix_sand_oa_record_org_id', 'ix_sand_oa_record_scope', $sql);
        file_put_contents($file, $sql);
        $problems = (new PluginChecker())->check($root);

        self::assertContains('PostgreSQL 迁移缺少 org_id 索引：0001_create_record.sql', $problems);
    }

    public function testAcceptsIncrementalMigrationWithoutCreateTable(): void
    {
        $root = $this->makePlugin();
        foreach ([$root . '/migrations/0001_create_record.sql', $root . '/migrations/mysql/0001_create_record.sql'] as $file) {
            file_put_contents($file, "ALTER TABLE sand_oa_record ADD COLUMN note varchar(200);\n");
        }
        $problems = (new PluginChecker())->check($root);

        self::assertNotContains('PostgreSQL 迁移缺少雪花 bigint 主键列：0001_create_record.sql', $problems);
        self::assertNotContains('MySQL 迁移缺少雪花 bigint 主键列：0001_create_record.sql', $problems);
    }

    public function testAcceptsTemporaryStagingTable(): void
    {
        $root = $this->makePlugin();
        $file = $root . '/migrations/0001_create_record.sql';
        file_put_contents($file, "CREATE TEMPORARY TABLE sand_oa_stage (id bigint NOT NULL);\n");
        $problems = (new PluginChecker())->check($root);

        self::assertNotContains('PostgreSQL 迁移缺少 bigint org_id：0001_create_record.sql', $problems);
        self::assertNotContains('PostgreSQL 迁移缺少审计字段 create_time：0001_create_record.sql', $problems);
    }

    public function testAcceptsGrantInsideTableName(): void
    {
        $root = $this->makeTestDir();
        (new PluginScaffolder())->create($root, PluginDefinition::make('sand-oa', '办公自动化', 'access_grant'));

        self::assertSame([], (new PluginChecker())->check($root));
    }

    public function testKeepsScanningMysqlAfterEscapedApostrophe(): void
    {
        $root = $this->makePlugin();
        $file = $root . '/migrations/mysql/0001_create_record.sql';
        file_put_contents($file, <<<'SQL'
INSERT INTO sand_oa_record (id, org_id, title, state) VALUES (1, 1, 'it\'s seed', 'draft');
CREATE TABLE sand_oa_extra (id bigint NOT NULL);
SQL);
        $problems = (new PluginChecker())->check($root);

        self::assertContains('MySQL 迁移缺少 bigint org_id：0001_create_record.sql', $problems);
    }

    public function testKeepsScanningPostgresAfterEscapeString(): void
    {
        $root = $this->makePlugin();
        $file = $root . '/migrations/0001_create_record.sql';
        file_put_contents($file, <<<'SQL'
INSERT INTO sand_oa_record (id, org_id, title, state) VALUES (1, 1, E'it\'s seed', 'draft');
CREATE TABLE sand_oa_extra (id bigint NOT NULL);
SQL);
        $problems = (new PluginChecker())->check($root);

        self::assertContains('PostgreSQL 迁移缺少 bigint org_id：0001_create_record.sql', $problems);
    }

    public function testAcceptsCopyProgramInsideMysqlDoubleQuotedValue(): void
    {
        $root = $this->makePlugin();
        $file = $root . '/migrations/mysql/0001_create_record.sql';
        file_put_contents($file, (string) file_get_contents($file) . "\nINSERT INTO sand_oa_record (id, org_id, title, state) VALUES (1, 1, \"x; Copy of Program\", 'draft');\n");
        $problems = (new PluginChecker())->check($root);

        self::assertNotContains('MySQL 迁移含禁止内容 COPY ... PROGRAM：0001_create_record.sql', $problems);
    }

    public function testAcceptsCopyProgramInsideQuotedValue(): void
    {
        $root = $this->makePlugin();
        $file = $root . '/migrations/0001_create_record.sql';
        file_put_contents($file, (string) file_get_contents($file) . "\nINSERT INTO sand_oa_record (id, org_id, title, state) VALUES (1, 1, 'x; Copy of Program', 'draft');\n");
        $problems = (new PluginChecker())->check($root);

        self::assertNotContains('PostgreSQL 迁移含禁止内容 COPY ... PROGRAM：0001_create_record.sql', $problems);
    }

    public function testAcceptsCopyProgramInsideDollarValue(): void
    {
        $root = $this->makePlugin();
        $file = $root . '/migrations/0001_create_record.sql';
        file_put_contents($file, (string) file_get_contents($file) . "\nINSERT INTO sand_oa_record (id, org_id, title, state) VALUES (1, 1, \$note\$x; Copy of Program\$note\$, 'draft');\n");
        $problems = (new PluginChecker())->check($root);

        self::assertNotContains('PostgreSQL 迁移含禁止内容 COPY ... PROGRAM：0001_create_record.sql', $problems);
    }

    public function testFindsCopyProgramStatement(): void
    {
        $root = $this->makePlugin();
        $file = $root . '/migrations/0001_create_record.sql';
        file_put_contents($file, (string) file_get_contents($file) . "\nCOPY sand_oa_record FROM PROGRAM 'cat /tmp/input';\n");
        $problems = (new PluginChecker())->check($root);

        self::assertContains('PostgreSQL 迁移含禁止内容 COPY ... PROGRAM：0001_create_record.sql', $problems);
    }

    public function testFindsGrantStatement(): void
    {
        $root = $this->makePlugin();
        $file = $root . '/migrations/0001_create_record.sql';
        file_put_contents($file, (string) file_get_contents($file) . "\nGRANT SELECT ON sand_oa_record TO someone;\n");
        $problems = (new PluginChecker())->check($root);

        self::assertContains('PostgreSQL 迁移含禁止内容 GRANT：0001_create_record.sql', $problems);
    }

    public function testFindsCreateOrReplaceFunction(): void
    {
        $root = $this->makePlugin();
        $file = $root . '/migrations/0001_create_record.sql';
        file_put_contents($file, "CREATE OR REPLACE FUNCTION sand_oa_bad() RETURNS integer LANGUAGE sql AS $$ SELECT 1 $$;\n");
        $problems = (new PluginChecker())->check($root);

        self::assertContains('PostgreSQL 迁移含禁止内容 CREATE FUNCTION：0001_create_record.sql', $problems);
    }

    public function testFindsGrantAfterLeadingComment(): void
    {
        $root = $this->makePlugin();
        $file = $root . '/migrations/0001_create_record.sql';
        file_put_contents($file, "-- 授权语句被注释挡在前面\nGRANT SELECT ON sand_oa_record TO someone;\n");
        $problems = (new PluginChecker())->check($root);

        self::assertContains('PostgreSQL 迁移含禁止内容 GRANT：0001_create_record.sql', $problems);
    }

    public function testFindsLegacyPackageReference(): void
    {
        $root = $this->makePlugin();
        file_put_contents($root . '/server/src/Legacy.php', "<?php\n\ndeclare(strict_types=1);\n\n// sand-package\n");
        $problems = (new PluginChecker())->check($root);

        self::assertContains('存在已下线或禁止引用 sand-package：server/src/Legacy.php', $problems);
    }

    public function testFindsMissingStrictTypes(): void
    {
        $root = $this->makePlugin();
        file_put_contents($root . '/server/src/Bad.php', "<?php\n\nfinal class Bad\n{\n}\n");
        $problems = (new PluginChecker())->check($root);

        self::assertContains('PHP 文件缺少 declare(strict_types=1)：server/src/Bad.php', $problems);
    }

    public function testCliGeneratesAndChecks(): void
    {
        $root = $this->makeTestDir();
        $init = dirname(__DIR__, 2) . '/bin/sand-plugin-init';
        $check = dirname(__DIR__, 2) . '/bin/sand-plugin-check';
        $initCommand = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($init)
            . ' ' . escapeshellarg($root) . ' --app=sand-oa --title=办公自动化';
        exec($initCommand, $output, $code);
        self::assertSame(0, $code, implode("\n", $output));

        $checkCommand = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($check) . ' ' . escapeshellarg($root);
        exec($checkCommand, $checkOutput, $checkCode);
        self::assertSame(0, $checkCode, implode("\n", $checkOutput));
        self::assertStringContainsString('PASS', implode("\n", $checkOutput));
    }

    private function makePlugin(): string
    {
        $root = $this->makeTestDir();
        (new PluginScaffolder())->create($root, PluginDefinition::make('sand-oa', '办公自动化'));

        return $root;
    }

    private function makeTestDir(): string
    {
        $root = sys_get_temp_dir() . '/sand-plugin-scaffold-' . getmypid() . '-' . bin2hex(random_bytes(6));
        if (!mkdir($root, 0700) && !is_dir($root)) {
            self::fail('无法创建测试临时目录');
        }
        $this->testDirs[] = $root;

        return $root;
    }

    private function removeTree(string $root): void
    {
        $prefix = sys_get_temp_dir() . '/sand-plugin-scaffold-';
        if (!str_starts_with($root, $prefix)) {
            self::fail('拒绝清理测试临时目录之外的路径');
        }
        if (is_link($root) || is_file($root)) {
            unlink($root);
            return;
        }
        if (!is_dir($root)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }
            $path = $file->getPathname();
            if ($file->isDir() && !$file->isLink()) {
                rmdir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($root);
    }
}
