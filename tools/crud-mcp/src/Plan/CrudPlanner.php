<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Plan;

use Sandadmin\CrudMcp\Contract\CandidatePlan;
use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\CrudPlannerInterface;
use Sandadmin\CrudMcp\Contract\ErrorCode;
use Sandadmin\CrudMcp\Contract\PlannedFile;
use Sandadmin\CrudMcp\Contract\ProjectProfile;

/**
 * 规格归一化、冲突检测、依赖闭包与不可变变更计划器。
 */
final readonly class CrudPlanner implements CrudPlannerInterface
{
    /** @var list<string> */
    private const array CONTRACT_ARTIFACTS = [
        'server/plugin/sandadmin/contract/openapi.yaml',
        'server/plugin/sandadmin/config/route.generated.php',
        'server/plugin/sandadmin/config/plugin-routes.generated.json',
        'server/plugin/sandadmin/config/connection-budget.generated.json',
        'server/plugin/sandadmin/src/Contract/Generated/PluginHttpInvoker.php',
        'server/plugin/sandadmin/src/Contract/Generated/PermissionRegistry.php',
        'server/plugin/sandadmin/src/Contract/Generated/McpToolRegistry.php',
        'server/plugin/sandadmin/src/Contract/Generated/ErrorCodeRegistry.php',
        'server/plugin/sandadmin/resource/translations/zh_CN/error.php',
        'admin-web/src/api/v1/contract.generated.ts',
    ];

    public function __construct(
        private SpecNormalizer $normalizer = new SpecNormalizer(),
    ) {
    }

    /**
     * @param array<string, mixed> $spec
     */
    public function plan(ProjectProfile $profile, array $spec): CandidatePlan
    {
        $normalized = $this->normalizer->normalize($spec);
        $this->assertNameFit($normalized->names);
        $this->assertConstraintFit($normalized);

        $contract = $this->content($profile->repoRoot . '/' . $profile->contractPath);
        $idPath = $profile->backendRoot . '/database/id-strategy.json';
        $idRaw = $this->content($profile->repoRoot . '/' . $idPath);
        $idStrategy = json_decode($idRaw, true);
        if (!is_array($idStrategy)) {
            $idStrategy = [];
        }
        $migrationRaw = $this->migrationContents($profile);
        $idRows = [];
        foreach ($idStrategy as $key => $value) {
            if (is_string($key)) {
                $idRows[$key] = $value;
            }
        }
        $idStrategy = $idRows;

        $tableInSql = $this->tableInSql($normalized->names->tableName, $migrationRaw);
        $tableRow = $this->tableRow($idStrategy, $normalized->names->tableName);
        $apiExists = $this->apiExists($contract, $normalized->names->apiPath);
        $rowExists = $tableRow !== null;
        if ($tableInSql !== $rowExists) {
            $this->blocked('迁移表结构与 id-strategy 编号登记只有一侧存在，必须人工处理漂移', [
                'table' => $normalized->names->tableName,
                'migration_exists' => $tableInSql,
                'id_strategy_exists' => $rowExists,
            ]);
        }
        $tableExists = $tableInSql && $rowExists;

        $this->assertPermissionClear($contract, $normalized);
        $this->assertIdClear($normalized, $tableRow, $idStrategy);

        if ($tableExists !== $apiExists) {
            $this->blocked('表结构与接口契约只有一侧存在，必须人工处理漂移', [
                'table' => $normalized->names->tableName,
                'api_path' => $normalized->names->apiPath,
                'table_exists' => $tableExists,
                'api_exists' => $apiExists,
            ]);
        }

        $columns = $tableExists ? $this->tableColumns($normalized->names->tableName, $migrationRaw) : [];
        $missing = [];
        foreach ($normalized->fields as $field) {
            if (!in_array($field->name, $columns, true)) {
                $missing[] = $field->name;
            }
        }

        $mode = $tableExists ? ($missing === [] ? 'noop' : 'extend') : 'create';
        if ($mode === 'extend') {
            foreach ($normalized->fields as $field) {
                if (in_array($field->name, $missing, true) && !$field->nullable && !$field->hasDefault) {
                    $this->blocked('扩展已有表的非空字段必须显式 nullable 或提供默认值，避免破坏已有数据行', [
                        'field' => $field->name,
                        'table' => $normalized->names->tableName,
                    ]);
                }
            }
        }
        if ($normalized->mode !== 'auto' && $normalized->mode !== $mode) {
            $this->blocked('指定模式与项目现状不一致', [
                'expected' => $normalized->mode,
                'actual' => $mode,
                'resource' => $normalized->names->resource,
            ]);
        }

        $sequence = $this->nextSequence($profile);
        if ($mode === 'create') {
            $this->assertCreateMigrationClear($profile, $normalized->names, $sequence);
        }

        if ($mode === 'noop') {
            return new CandidatePlan(
                planId: $this->planId($normalized, $mode, $sequence, $missing),
                module: $normalized->names->module,
                resource: $normalized->names->singularSnake,
                baseHead: $profile->headCommit,
                readSet: $this->digests($profile, $this->readPaths($profile, $normalized, [])),
                writeSet: [],
                files: [],
                runContractBuild: false,
            );
        }

        $paths = $this->changePaths($profile, $normalized, $mode, $sequence);
        $writeSet = array_keys($paths);
        sort($writeSet, SORT_STRING);
        $files = [];
        $first = true;
        foreach ($writeSet as $path) {
            $reason = $first
                ? PlanPayload::encode($normalized, $mode, $sequence, $missing)
                : 'crud-' . $mode . '-' . $normalized->names->singularSnake;
            $files[] = new PlannedFile(
                path: $path,
                action: $paths[$path],
                generated: in_array($path, self::CONTRACT_ARTIFACTS, true)
                    || str_contains($path, '/tests/Contract/Generated/'),
                reason: $reason,
            );
            $first = false;
        }

        return new CandidatePlan(
            planId: $this->planId($normalized, $mode, $sequence, $missing),
            module: $normalized->names->module,
            resource: $normalized->names->singularSnake,
            baseHead: $profile->headCommit,
            readSet: $this->digests($profile, $this->readPaths($profile, $normalized, $writeSet)),
            writeSet: $writeSet,
            files: $files,
            runContractBuild: $normalized->runContractBuild,
        );
    }

    private function assertNameFit(NameMap $names): void
    {
        $core = preg_replace('/^sand_[a-z0-9]+_/', '', $names->tableName);
        $words = is_string($core) ? explode('_', $core) : [];
        if ($core === null || count($words) > 3 || strlen((string) $core) > 30) {
            $this->blocked('表名去前缀后超过三词或三十字符上限', ['table' => $names->tableName]);
        }
        foreach ([$names->tableName, $names->apiPath, $names->permissionBase, $names->constantBase] as $name) {
            if ($name === '') {
                $this->blocked('派生命名不能为空', ['resource' => $names->resource]);
            }
        }
        if (strlen($names->tableName) > 63) {
            $this->blocked('表名超过 PostgreSQL 63 字节标识上限', ['table' => $names->tableName]);
        }
    }

    private function assertConstraintFit(NormalizedSpec $spec): void
    {
        $table = $spec->names->tableName;
        $names = ['ck_' . $table . '_version'];
        foreach ($spec->fields as $field) {
            if ($field->unique) {
                $names[] = 'uk_' . $table . '_' . $field->name;
            }
        }
        foreach ($names as $name) {
            if (strlen($name) > 63) {
                $this->blocked('约束名超过 PostgreSQL 63 字节标识上限', ['constraint' => $name]);
            }
        }
    }

    /**
     * @param array<string, string> $migrationRaw
     */
    private function tableInSql(string $table, array $migrationRaw): bool
    {
        foreach ($migrationRaw as $sql) {
            if (preg_match('/\bCREATE\s+TABLE\s+' . preg_quote($table, '/') . '\b/i', $sql) === 1
                || preg_match('/\bALTER\s+TABLE\s+' . preg_quote($table, '/') . '\b/i', $sql) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $idStrategy
     *
     * @return array<string, mixed>|null
     */
    private function tableRow(array $idStrategy, string $table): ?array
    {
        $tables = $idStrategy['tables'] ?? null;
        if (!is_array($tables)) {
            return null;
        }
        $row = null;
        foreach ($tables as $key => $value) {
            if ($key === $table) {
                $row = $value;
                break;
            }
        }
        if (!is_array($row)) {
            return null;
        }
        $result = [];
        foreach ($row as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    private function apiExists(string $contract, string $apiPath): bool
    {
        return preg_match('/^  ' . preg_quote($apiPath, '/') . ':\s*$/m', $contract) === 1;
    }

    private function assertPermissionClear(string $contract, NormalizedSpec $spec): void
    {
        preg_match_all('/x-permission:\s*([A-Za-z0-9:_-]+)/', $contract, $matches);
        preg_match_all('/(?:menu_key|key):\s*([A-Za-z0-9:_-]+)/', $contract, $menuMatches);
        $existing = array_merge($matches[1], $menuMatches[1]);
        $wantedKey = $this->normalizer->permissionKey($spec->names->permissionBase);
        foreach ($existing as $code) {
            $key = $this->normalizer->permissionKey($code);
            if ($key === $wantedKey && $code !== $spec->names->permissionBase) {
                $this->blocked('权限资源段冒号/连字符归一后与既有权限碰撞', [
                    'existing' => $code,
                    'planned' => $spec->names->permissionBase,
                ]);
            }
        }
    }

    /**
     * @param array<string, mixed>|null $tableRow
     * @param array<string, mixed>      $idStrategy
     */
    private function assertIdClear(NormalizedSpec $spec, ?array $tableRow, array $idStrategy): void
    {
        $table = $spec->names->tableName;
        $controlled = $idStrategy['controlled_tables'] ?? [];
        $deferred = $idStrategy['deferred_tables'] ?? [];
        if ((is_array($controlled) && in_array($table, $controlled, true))
            || (is_array($deferred) && in_array($table, $deferred, true))) {
            $this->blocked('目标表处于编号切换受控或延期清单，禁止自动规划', ['table' => $table]);
        }
        if ($tableRow === null) {
            return;
        }

        $target = $tableRow['target_strategy'] ?? '';
        $write = $tableRow['write_strategy'] ?? '';
        $physical = $tableRow['physical_key'] ?? '';
        if ($spec->idStrategy === 'snowflake') {
            if ($physical !== 'snowflake_bigint') {
                $this->blocked('持续增长表物理主键不是雪花 bigint，硬拦截', [
                    'table' => $table,
                    'physical_key' => $physical,
                ]);
            }
            if ($target !== 'application_snowflake' || $write !== 'application_snowflake') {
                $this->blocked('持续增长表编号策略未完成雪花切换，硬拦截', [
                    'table' => $table,
                    'write_strategy' => $write,
                    'target_strategy' => $target,
                ]);
            }
            return;
        }
        if ($physical === 'snowflake_bigint') {
            $this->blocked('数量可预见表物理主键误用雪花 bigint，硬拦截', [
                'table' => $table,
                'physical_key' => $physical,
            ]);
        }
        if ($target !== 'database_auto_increment' || $write !== 'database_auto_increment') {
            $this->blocked('数量可预见表编号策略不是数据库自增，硬拦截', [
                'table' => $table,
                'write_strategy' => $write,
                'target_strategy' => $target,
            ]);
        }
    }

    /**
     * @param array<string, string> $migrationRaw
     *
     * @return list<string>
     */
    private function tableColumns(string $table, array $migrationRaw): array
    {
        $columns = [];
        foreach ($migrationRaw as $sql) {
            if (preg_match('/CREATE\s+TABLE\s+' . preg_quote($table, '/') . '\s*\((.*?)\n\)/is', $sql, $match) === 1) {
                foreach (explode("\n", $match[1]) as $line) {
                    if (preg_match('/^\s*([a-z][a-z0-9_]*)\s+/i', $line, $column) === 1) {
                        $name = strtolower($column[1]);
                        if (!in_array($name, ['constraint', 'primary', 'unique', 'check', 'foreign'], true)) {
                            $columns[$name] = true;
                        }
                    }
                }
            }
            if (preg_match_all(
                '/ALTER\s+TABLE\s+' . preg_quote($table, '/') . '\s+(.*?);/is',
                $sql,
                $alterBodies,
            ) !== false) {
                foreach ($alterBodies[1] as $body) {
                    if (preg_match_all('/\b(ADD|DROP)\s+(?:COLUMN\s+)?([a-z][a-z0-9_]*)/i', $body, $operations, PREG_SET_ORDER) === false) {
                        continue;
                    }
                    foreach ($operations as $operation) {
                        $lower = strtolower($operation[2]);
                        if ($lower === 'constraint') {
                            continue;
                        }
                        if (strtoupper($operation[1]) === 'ADD') {
                            $columns[$lower] = true;
                        } else {
                            unset($columns[$lower]);
                        }
                    }
                }
            }
        }
        $names = array_keys($columns);
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * @param list<string> $writeSet
     *
     * @return list<string>
     */
    private function readPaths(ProjectProfile $profile, NormalizedSpec $spec, array $writeSet): array
    {
        $paths = [
            $profile->contractPath,
            $profile->backendRoot . '/database/id-strategy.json',
            $profile->migrationsDir . '/schema-contract.json',
            $profile->migrationsDir . '/mysql/schema-contract.json',
            'admin-web/src/routes/index.tsx',
            'admin-web/src/i18n/i18n.ts',
            'server/plugin/sandadmin/src/Module/Org/PostService.php',
            'admin-web/src/api/v1/posts.ts',
            'admin-web/src/pages/org/posts/PostsPage.tsx',
            'server/plugin/sandadmin/src/Module/Announcement/AnnouncementService.php',
            'admin-web/src/pages/data/AnnouncementsPage.tsx',
        ];
        foreach ($profile->publishedMigrations as $migration) {
            $paths[] = $migration;
        }
        if ($spec->runContractBuild) {
            $generated = $profile->repoRoot . '/' . $profile->backendRoot . '/tests/Contract/Generated';
            $tests = glob($generated . '/*ContractTest.php');
            if (is_array($tests)) {
                sort($tests, SORT_STRING);
                foreach ($tests as $test) {
                    if (is_file($test)) {
                        $paths[] = $profile->backendRoot . '/tests/Contract/Generated/' . basename($test);
                    }
                }
            }
        }
        foreach ($writeSet as $path) {
            $paths[] = $path;
        }
        foreach ($this->dependencyPaths($profile, $spec) as $dependencyPath) {
            $paths[] = $dependencyPath;
        }
        $paths = array_values(array_unique($paths));
        sort($paths, SORT_STRING);

        return $paths;
    }

    /**
     * 递归解析同模块 Service 引用，得到依赖闭包的只读路径。
     *
     * @return list<string>
     */
    private function dependencyPaths(ProjectProfile $profile, NormalizedSpec $spec): array
    {
        $paths = [];
        $pending = $spec->dependsOn;
        $seen = [];
        while ($pending !== []) {
            $dependency = array_shift($pending);
            if (isset($seen[$dependency])) {
                continue;
            }
            $seen[$dependency] = true;
            $pascal = $this->pascal($dependency);
            $base = $profile->backendRoot . '/src/Module/' . $spec->names->modulePascal . '/' . $pascal;
            foreach (['.php', 'Query.php', 'Repository.php', 'Service.php'] as $suffix) {
                $paths[] = $base . $suffix;
            }
            $service = $profile->repoRoot . '/' . $base . 'Service.php';
            $raw = is_file($service) ? file_get_contents($service) : false;
            if (!is_string($raw)) {
                continue;
            }
            $pattern = '/Sandadmin\\\\Module\\\\' . preg_quote($spec->names->modulePascal, '/') . '\\\\([A-Za-z][A-Za-z0-9]*)Service/';
            if (preg_match_all($pattern, $raw, $matches) === false) {
                continue;
            }
            foreach ($matches[1] as $class) {
                $snake = $this->snake($class);
                if (!isset($seen[$snake])) {
                    $pending[] = $snake;
                }
            }
        }
        $paths = array_values(array_unique($paths));
        sort($paths, SORT_STRING);

        return $paths;
    }

    private function pascal(string $snake): string
    {
        return str_replace(' ', '', ucwords(str_replace('_', ' ', $snake)));
    }

    private function snake(string $value): string
    {
        $spaced = preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '_', trim($value));
        $clean = strtolower((string) $spaced);
        $clean = (string) preg_replace('/[^a-z0-9]+/', '_', $clean);

        return trim((string) preg_replace('/_+/', '_', $clean), '_');
    }

    /**
     * @param list<string> $paths
     *
     * @return array<string, ?string>
     */
    private function digests(ProjectProfile $profile, array $paths): array
    {
        $result = [];
        foreach ($paths as $path) {
            if (is_dir($profile->repoRoot . '/' . $path)) {
                continue;
            }
            $file = $profile->repoRoot . '/' . $path;
            $hash = is_file($file) ? hash_file('sha256', $file) : false;
            $result[$path] = is_string($hash) ? $hash : null;
        }
        ksort($result, SORT_STRING);

        return $result;
    }

    /**
     * @return array<string, string> 路径 => create/update
     */
    private function changePaths(ProjectProfile $profile, NormalizedSpec $spec, string $mode, int $sequence): array
    {
        $names = $spec->names;
        $seq = str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
        $fileStem = $mode === 'create'
            ? 'create_' . $names->singularSnake
            : 'add_' . $names->singularSnake . '_fields';
        $paths = [
            $profile->migrationsDir . '/' . $seq . '_' . $fileStem . '.sql',
            $profile->migrationsDir . '/' . $seq . '_' . $fileStem . '.down.sql',
            $profile->migrationsDir . '/mysql/' . $seq . '_' . $fileStem . '.sql',
            $profile->migrationsDir . '/mysql/' . $seq . '_' . $fileStem . '.down.sql',
            $profile->migrationsDir . '/schema-contract.json',
            $profile->migrationsDir . '/mysql/schema-contract.json',
            $profile->contractPath,
        ];
        if ($mode === 'create') {
            $paths[] = $profile->backendRoot . '/database/id-strategy.json';
        }

        $moduleDir = $profile->backendRoot . '/src/Module/' . $names->modulePascal;
        $paths = array_merge($paths, [
            $moduleDir . '/' . $names->singularPascal . '.php',
            $moduleDir . '/' . $names->singularPascal . 'Query.php',
            $moduleDir . '/' . $names->singularPascal . 'Repository.php',
            $moduleDir . '/' . $names->singularPascal . 'Service.php',
            $profile->backendRoot . '/src/Http/' . $names->modulePascal . 'Controller.php',
            'server/plugin/sandadmin/tests/Unit/Module/' . $names->modulePascal . '/' . $names->singularPascal . 'ServiceTest.php',
            'admin-web/src/api/v1/' . $names->pluralCamel . '.ts',
            'admin-web/src/pages/' . $names->moduleKebab . '/' . $names->pluralKebab . '/' . $names->pluralPascal . 'Page.tsx',
            'admin-web/src/pages/' . $names->moduleKebab . '/' . $names->pluralKebab . '/' . $names->pluralPascal . 'Page.test.tsx',
            'admin-web/src/routes/modules/' . $names->moduleCamel . '.tsx',
            'admin-web/src/i18n/locales/zh-CN/' . $names->moduleCamel . '.ts',
        ]);

        if ($spec->runContractBuild) {
            foreach (self::CONTRACT_ARTIFACTS as $artifact) {
                $paths[] = $artifact;
            }
            $tagClass = $names->modulePascal;
            $paths[] = 'server/plugin/sandadmin/tests/Contract/Generated/' . $tagClass . 'ContractTest.php';
            $paths[] = 'server/plugin/sandadmin/tests/Contract/Generated/ContractSurfaceTest.php';
        }

        $result = [];
        foreach (array_values(array_unique($paths)) as $path) {
            $result[$path] = is_file($profile->repoRoot . '/' . $path)
                ? PlannedFile::ACTION_UPDATE
                : PlannedFile::ACTION_CREATE;
        }
        foreach ([
            $profile->migrationsDir . '/' . $seq . '_' . $fileStem . '.sql',
            $profile->migrationsDir . '/' . $seq . '_' . $fileStem . '.down.sql',
            $profile->migrationsDir . '/mysql/' . $seq . '_' . $fileStem . '.sql',
            $profile->migrationsDir . '/mysql/' . $seq . '_' . $fileStem . '.down.sql',
        ] as $migration) {
            if (($result[$migration] ?? null) === PlannedFile::ACTION_UPDATE) {
                $this->blocked('迁移序号或文件名与已发布迁移重复，硬拦截', ['path' => $migration]);
            }
        }

        return $result;
    }

    /**
     * @return array<string, string>
     */
    private function migrationContents(ProjectProfile $profile): array
    {
        $contents = [];
        foreach ($profile->publishedMigrations as $migration) {
            if (!str_ends_with($migration, '.sql') || str_ends_with($migration, '.down.sql')) {
                continue;
            }
            $contents[$migration] = $this->content($profile->repoRoot . '/' . $migration);
        }

        return $contents;
    }

    private function content(string $path): string
    {
        $raw = is_file($path) ? file_get_contents($path) : false;

        return is_string($raw) ? $raw : '';
    }

    private function nextSequence(ProjectProfile $profile): int
    {
        $max = 0;
        foreach ($profile->publishedMigrations as $migration) {
            $base = basename($migration);
            if (preg_match('/^(\d{4})_/', $base, $match) === 1) {
                $max = max($max, (int) $match[1]);
            }
        }

        return $max + 1;
    }

    private function assertCreateMigrationClear(ProjectProfile $profile, NameMap $names, int $sequence): void
    {
        $wanted = 'create_' . $names->singularSnake;
        foreach ($profile->publishedMigrations as $migration) {
            $base = basename($migration);
            if (preg_match('/^\d{4}_' . preg_quote($wanted, '/') . '(?:\.down)?\.sql$/', $base) === 1) {
                $this->blocked('目标资源已有同名建表迁移，禁止重复创建', [
                    'migration' => $migration,
                    'table' => $names->tableName,
                ]);
            }
        }
        $seq = str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
        foreach ($profile->publishedMigrations as $migration) {
            $base = basename($migration);
            if (str_starts_with($base, $seq . '_')) {
                $this->blocked('下一迁移序号已被占用，禁止重复编号', ['migration' => $migration]);
            }
        }
    }

    /**
     * @param list<string> $missing
     */
    private function planId(NormalizedSpec $spec, string $mode, int $sequence, array $missing): string
    {
        $json = json_encode([
            'spec' => $spec->toArray(),
            'mode' => $mode,
            'sequence' => $sequence,
            'missing' => $missing,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return 'plan-' . substr(hash('sha256', is_string($json) ? $json : ''), 0, 20);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function blocked(string $message, array $context): never
    {
        throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '规划被拦截：' . $message, $context);
    }
}
