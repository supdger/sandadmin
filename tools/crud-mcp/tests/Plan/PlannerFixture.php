<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tests\Plan;

use Sandadmin\CrudMcp\Contract\ProjectProfile;

/**
 * 规划器测试专用最小宿主夹具；每次用完必须递归删除。
 */
final class PlannerFixture
{
    /** @var list<string> */
    private static array $roots = [];

    /**
     * @param list<string> $migrations
     */
    public static function profile(array $migrations = []): ProjectProfile
    {
        $root = sys_get_temp_dir() . '/crud-planner-fixture-' . bin2hex(random_bytes(6));
        self::$roots[] = $root;
        self::write($root . '/contract/openapi.yaml', self::contract());
        $idRaw = file_get_contents(dirname(__DIR__) . '/fixtures/planner/id-strategy.json');
        if (!is_string($idRaw)) {
            throw new \RuntimeException('规划夹具编号策略不可读');
        }
        $idDecoded = json_decode($idRaw, true);
        if (!is_array($idDecoded)) {
            throw new \RuntimeException('规划夹具编号策略不是对象');
        }
        /** @var array<string, mixed> $idRows */
        $idRows = $idDecoded;
        foreach ($migrations as $migration) {
            if (!str_contains($migration, 'create_post')) {
                continue;
            }
            $table = str_contains($migration, 'create_post_category') ? 'sand_system_post_category' : 'sand_system_post';
            $tables = $idRows['tables'] ?? [];
            if (!is_array($tables)) {
                $tables = [];
            }
            $tables[$table] = [
                'physical_key' => 'int_auto_increment',
                'write_strategy' => 'database_auto_increment',
                'target_strategy' => 'database_auto_increment',
                'writers' => ['Sandadmin\Module\System\PostService::create'],
                'cutover_gate' => 'none',
            ];
            $idRows['tables'] = $tables;
        }
        $idRaw = json_encode($idRows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($idRaw)) {
            throw new \RuntimeException('规划夹具编号策略不可序列化');
        }
        self::write($root . '/server/plugin/sandadmin/database/id-strategy.json', $idRaw . "
");
        self::write($root . '/server/plugin/sandadmin/database/migrations/schema-contract.json', self::schema('pgsql', $migrations));
        self::write($root . '/server/plugin/sandadmin/database/migrations/mysql/schema-contract.json', self::schema('mysql', $migrations));
        self::write($root . '/admin-web/src/routes/index.tsx', "export default [];\n");
        self::write($root . '/admin-web/src/i18n/i18n.ts', "export default {};\n");
        self::write($root . '/server/plugin/sandadmin/src/Module/Org/PostService.php', "<?php\n// user_count 与 POST 只是反误伤样例\n");
        self::write($root . '/admin-web/src/api/v1/posts.ts', "export const method = 'POST';\n");
        self::write($root . '/admin-web/src/pages/org/posts/PostsPage.tsx', "export function PostsPage() { return null; }\n");
        self::write($root . '/server/plugin/sandadmin/src/Module/Announcement/AnnouncementService.php', "<?php\n// /data/notice\n");
        self::write($root . '/admin-web/src/pages/data/AnnouncementsPage.tsx', "export function AnnouncementsPage() { return null; }\n");

        foreach ($migrations as $migration) {
            $sql = str_contains($migration, 'create_post_category')
                ? "CREATE TABLE sand_system_post_category (\n    id integer,\n    name varchar(255)\n);\n"
                : "CREATE TABLE sand_system_post (\n    id integer,\n    name varchar(255)\n);\n";
            self::write($root . '/' . $migration, $sql);
        }

        return new ProjectProfile(
            repoRoot: $root,
            branch: 'fixture',
            headCommit: str_repeat('0', 40),
            backendRoot: 'server/plugin/sandadmin',
            frontendRoot: 'admin-web',
            contractPath: 'contract/openapi.yaml',
            migrationsDir: 'server/plugin/sandadmin/database/migrations',
            publishedMigrations: $migrations,
            pluginDirs: [],
            capabilities: ['confidence:high'],
        );
    }

    public static function cleanup(): void
    {
        foreach (self::$roots as $root) {
            self::remove($root);
        }
        self::$roots = [];
    }

    private static function contract(): string
    {
        $raw = file_get_contents(dirname(__DIR__) . '/fixtures/planner/minimal-contract.yaml');
        if (!is_string($raw)) {
            throw new \RuntimeException('规划夹具契约不可读');
        }

        return $raw;
    }

    /**
     * @param list<string> $migrations
     */
    private static function schema(string $dialect, array $migrations = []): string
    {
        $name = $dialect === 'mysql' ? 'mysql-schema-contract.json' : 'schema-contract.json';
        $raw = file_get_contents(dirname(__DIR__) . '/fixtures/planner/' . $name);
        if (!is_string($raw)) {
            throw new \RuntimeException('规划夹具结构清单不可读');
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('规划夹具结构清单不是对象');
        }
        $objects = [];
        foreach ($migrations as $migration) {
            if (!str_contains($migration, 'create_post')) {
                continue;
            }
            $table = str_contains($migration, 'create_post_category') ? 'sand_system_post_category' : 'sand_system_post';
            $key = ($dialect === 'mysql' ? 'table:mysql.' : 'table:public.') . $table;
            $objects[$key] = self::legacyTable($dialect);
        }
        if ($objects !== []) {
            $namespaces = $decoded['namespaces'] ?? [];
            if (!is_array($namespaces)) {
                throw new \RuntimeException('规划夹具 namespaces 不是对象');
            }
            $host = $namespaces['host'] ?? [];
            if (!is_array($host)) {
                throw new \RuntimeException('规划夹具 host 不是对象');
            }
            $versions = $host['versions'] ?? [];
            if (!is_array($versions)) {
                throw new \RuntimeException('规划夹具 versions 不是对象');
            }
            $versions['0001'] = [
                'complete' => true,
                'evidence' => 'fixture',
                'objects' => $objects,
            ];
            $host['versions'] = $versions;
            $host['managed_objects'] = array_keys($objects);
            $namespaces['host'] = $host;
            $decoded['namespaces'] = $namespaces;
        }
        $raw = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($raw)) {
            throw new \RuntimeException('规划夹具结构清单不可序列化');
        }

        return $raw . "\n";
    }

    /**
     * @return array<string, mixed>
     */
    private static function legacyTable(string $dialect): array
    {
        $mysql = $dialect === 'mysql';
        $column = static function (string $type, bool $nullable = false) use ($mysql): array {
            if ($mysql) {
                return [
                    'collation' => null,
                    'comment' => null,
                    'default' => null,
                    'extra' => '',
                    'generation' => null,
                    'nullable' => $nullable,
                    'type' => $type,
                ];
            }

            return [
                'collation' => null,
                'comment' => null,
                'default' => null,
                'generated' => '',
                'identity' => '',
                'nullable' => $nullable,
                'type' => $type,
            ];
        };
        $id = $column($mysql ? 'int unsigned' : 'integer');
        if ($mysql) {
            $id['extra'] = 'auto_increment';
        } else {
            $id['identity'] = 'd';
        }

        return [
            'columns' => [
                'id' => $id,
                'name' => $column($mysql ? 'varchar(255)' : 'character varying(255)'),
            ],
            'constraints' => [],
            'indexes' => [],
            'triggers' => [],
            'type' => 'table',
        ];
    }

    private static function write(string $path, string $content): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('无法创建夹具目录');
        }
        file_put_contents($path, $content);
    }

    private static function remove(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }
        if (is_file($path) || is_link($path)) {
            unlink($path);
            return;
        }
        $items = scandir($path);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item !== '.' && $item !== '..') {
                self::remove($path . '/' . $item);
            }
        }
        rmdir($path);
    }
}
