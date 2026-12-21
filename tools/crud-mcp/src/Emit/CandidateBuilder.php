<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Emit;

use Sandadmin\CrudMcp\Contract\CandidateBuilderInterface;
use Sandadmin\CrudMcp\Contract\CandidateFile;
use Sandadmin\CrudMcp\Contract\CandidatePlan;
use Sandadmin\CrudMcp\Contract\CandidateTree;
use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\ErrorCode;
use Sandadmin\CrudMcp\Contract\PlannedFile;
use Sandadmin\CrudMcp\Contract\ProjectProfile;
use Sandadmin\CrudMcp\Plan\PlanPayload;

/**
 * 候选树总装器：确定层精确生成，草稿层只在内存输出，绝不写盘。
 */
final readonly class CandidateBuilder implements CandidateBuilderInterface
{
    public function __construct(
        private MigrationEmitter $migrations = new MigrationEmitter(),
        private ContractEmitter $contracts = new ContractEmitter(),
        private IdStrategyEmitter $strategies = new IdStrategyEmitter(),
        private SchemaContractEmitter $schemas = new SchemaContractEmitter(),
        private TemplateEmitter $templates = new TemplateEmitter(),
        private TsLexicalEditor $tsEditor = new TsLexicalEditor(),
        private PhpLexicalEditor $phpEditor = new PhpLexicalEditor(),
    ) {
    }

    public function build(ProjectProfile $profile, CandidatePlan $plan): CandidateTree
    {
        if ($plan->files === []) {
            return new CandidateTree(
                planId: $plan->planId,
                rootDir: '',
                files: [],
                contractReport: ['mode' => 'noop', 'changed' => false],
            );
        }

        [$spec, $mode, $sequence, $missing] = $this->payload($plan);
        $migrationSql = $mode === 'create'
            ? $this->migrations->create($spec, $sequence)
            : $this->migrations->extend($spec, $sequence, $missing);
        $seq = str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
        $fileStem = $mode === 'create'
            ? 'create_' . $this->name($spec, 'singular_snake')
            : 'add_' . $this->name($spec, 'singular_snake') . '_fields';
        $base = $seq . '_' . $fileStem;
        $migrationMap = [
            $profile->migrationsDir . '/' . $base . '.sql' => $migrationSql['pg_up'],
            $profile->migrationsDir . '/' . $base . '.down.sql' => $migrationSql['pg_down'],
            $profile->migrationsDir . '/mysql/' . $base . '.sql' => $migrationSql['mysql_up'],
            $profile->migrationsDir . '/mysql/' . $base . '.down.sql' => $migrationSql['mysql_down'],
        ];

        $files = [];
        foreach ($plan->files as $planned) {
            if ($planned->action === PlannedFile::ACTION_DELETE) {
                $files[] = new CandidateFile($planned->path, $planned->action, null, null, 0);
                continue;
            }
            $content = $this->contentFor($profile, $planned, $spec, $mode, $migrationMap, $base);
            if ($content === null) {
                continue;
            }
            $files[] = $this->file($planned->path, $planned->action, $content);
        }
        usort($files, static fn (CandidateFile $left, CandidateFile $right): int => strcmp($left->path, $right->path));

        return new CandidateTree(
            planId: $plan->planId,
            rootDir: '',
            files: $files,
            contractReport: [
                'mode' => $mode,
                'sequence' => $sequence,
                'missing_fields' => $missing,
                'contract' => $this->contracts->fragment($spec, $mode),
                'id_strategy' => $this->strategies->fragment($spec),
                'summary' => $this->summary($files),
            ],
        );
    }

    /**
     * @param array<string, mixed>  $spec
     * @param array<string, string> $migrationMap
     */
    private function contentFor(
        ProjectProfile $profile,
        PlannedFile $planned,
        array $spec,
        string $mode,
        array $migrationMap,
        string $base,
    ): ?string {
        $path = $planned->path;
        if (isset($migrationMap[$path])) {
            return $migrationMap[$path];
        }
        $source = $this->read($profile, $path);
        if ($path === $profile->contractPath) {
            return $this->contracts->apply($source, $spec, $mode);
        }
        if ($path === $profile->backendRoot . '/database/id-strategy.json') {
            return $this->strategies->apply($source, $spec, $mode);
        }
        if ($path === $profile->migrationsDir . '/schema-contract.json') {
            return $this->schemas->apply(
                $source,
                $base . '.sql',
                $migrationMap[$profile->migrationsDir . '/' . $base . '.sql'] ?? '',
                $base . '.down.sql',
                $migrationMap[$profile->migrationsDir . '/' . $base . '.down.sql'] ?? '',
                $spec,
                'postgres',
            );
        }
        if ($path === $profile->migrationsDir . '/mysql/schema-contract.json') {
            return $this->schemas->apply(
                $source,
                $base . '.sql',
                $migrationMap[$profile->migrationsDir . '/mysql/' . $base . '.sql'] ?? '',
                $base . '.down.sql',
                $migrationMap[$profile->migrationsDir . '/mysql/' . $base . '.down.sql'] ?? '',
                $spec,
                'mysql',
            );
        }
        if ($planned->generated) {
            return $source !== '' ? $source : null;
        }
        if (str_ends_with($path, '.php')) {
            if ($planned->action === PlannedFile::ACTION_UPDATE && $source !== '') {
                if (str_ends_with($path, 'Controller.php')) {
                    return $this->applyControllerUpdate($path, $source, $spec);
                }

                return $source;
            }

            return $this->templates->backend($path, $spec);
        }
        if (str_ends_with($path, '.tsx') || str_ends_with($path, '.ts')) {
            if ($planned->action === PlannedFile::ACTION_UPDATE && $source !== '') {
                return $this->applyFrontendUpdate($path, $source, $spec);
            }

            return $this->templates->frontend($path, $spec);
        }

        return $source !== '' ? $source : null;
    }

    /**
     * @return array{0: array<string, mixed>, 1: string, 2: int, 3: list<string>}
     */
    private function payload(CandidatePlan $plan): array
    {
        foreach ($plan->files as $planned) {
            $decoded = PlanPayload::decode($planned->reason);
            if ($decoded === null) {
                continue;
            }
            $spec = $decoded['spec'] ?? null;
            $mode = $decoded['mode'] ?? null;
            $sequence = $decoded['sequence'] ?? null;
            $missing = $decoded['missing_fields'] ?? [];
            if (!is_array($spec) || !is_string($mode) || !is_int($sequence) || !is_array($missing)) {
                break;
            }
            $names = [];
            foreach ($missing as $name) {
                if (is_string($name)) {
                    $names[] = $name;
                }
            }

            $rows = [];
            foreach ($spec as $key => $value) {
                if (is_string($key)) {
                    $rows[$key] = $value;
                }
            }

            $rows['missing_fields'] = $names;
            $rows['resolved_mode'] = $mode;

            return [$rows, $mode, $sequence, $names];
        }

        throw new CrudMcpException(
            ErrorCode::INVALID_ARGUMENT,
            '变更计划缺少可解码的规划负载，拒绝生成候选树',
            ['plan_id' => $plan->planId],
        );
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function applyControllerUpdate(string $path, string $source, array $spec): string
    {
        $class = basename($path, '.php');
        $pluralCamel = $this->name($spec, 'plural_camel');
        $guard = 'function ' . $pluralCamel . 'Index(';
        $methods = "
    /** @param array<string, mixed> \$query */
"
            . '    public function ' . $pluralCamel . "Index(array \$query): array
"
            . "    {
"
            . "        return \$this->service->search(\$query);
"
            . "    }
"
            . "
    /** @param array<string, mixed> \$body */
"
            . '    public function ' . $pluralCamel . "Store(array \$body): array
"
            . "    {
"
            . "        return \$this->service->create(\$body);
"
            . "    }
"
            . "
    /** @param array<string, mixed> \$body */
"
            . '    public function ' . $pluralCamel . "Update(string \$id, array \$body): array
"
            . "    {
"
            . "        return \$this->service->update(\$id, \$body);
"
            . "    }
"
            . "
"
            . '    public function ' . $pluralCamel . "Destroy(string \$id): void
"
            . "    {
"
            . "        \$this->service->delete(\$id);
"
            . "    }
";

        return $this->phpEditor->insertIntoClass($source, $class, $methods, $guard);
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function applyFrontendUpdate(string $path, string $source, array $spec): string
    {
        if (str_contains($path, '/routes/modules/')) {
            $page = $this->name($spec, 'plural_pascal') . 'Page';
            $modulePath = $this->name($spec, 'module_kebab') . '/' . $this->name($spec, 'plural_kebab');
            $import = "import { {$page} } from '@/pages/" . $modulePath . '/' . $page . "';";
            $output = $this->tsEditor->insertOnce($source, 'after_imports', '', "
" . $import, $import);
            $routePath = '/' . $modulePath;
            $route = '  {' . "
"
                . "    path: '" . $routePath . "'," . "
"
                . '    element: <' . $page . ' />,' . "
"
                . "    handle: { title: " . $this->tsText($this->title($spec)) . ", permission: '"
                . $this->name($spec, 'permission_base') . ":index' }," . "
"
                . '  },' . "
";

            return $this->tsEditor->insertOnce($output, 'array_end', 'routes', $route, "path: '" . $routePath . "'");
        }
        if (str_contains($path, '/i18n/locales/')) {
            $key = $this->name($spec, 'plural_camel');
            $block = "
  " . $key . ': {' . "
"
                . '    title: ' . $this->tsText($this->title($spec)) . ",
"
                . '    subtitle: ' . $this->tsText('管理' . $this->title($spec)) . ",
"
                . '  },' . "
";

            return $this->tsEditor->insertOnce($source, 'object_end', '', $block, '  ' . $key . ':');
        }

        return $source;
    }

    private function file(string $path, string $action, string $content): CandidateFile
    {
        return new CandidateFile(
            path: $path,
            action: $action,
            content: $content,
            sha256: hash('sha256', $content),
            bytes: strlen($content),
        );
    }

    /**
     * @param list<CandidateFile> $files
     *
     * @return array<string, mixed>
     */
    private function summary(array $files): array
    {
        $paths = [];
        $bytes = 0;
        foreach ($files as $file) {
            $paths[] = $file->path;
            $bytes += $file->bytes;
        }
        sort($paths, SORT_STRING);

        return [
            'file_count' => count($files),
            'bytes' => $bytes,
            'paths_sha256' => hash('sha256', implode("\n", $paths)),
        ];
    }

    private function read(ProjectProfile $profile, string $path): string
    {
        $file = $profile->repoRoot . '/' . $path;
        $raw = is_file($file) ? file_get_contents($file) : false;

        return is_string($raw) ? $raw : '';
    }

    private function tsText(string $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '无法序列化前端文本', []);
        }

        return $json;
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function title(array $spec): string
    {
        $title = $spec['title'] ?? '资源管理';

        return is_string($title) ? $title : '资源管理';
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function name(array $spec, string $key): string
    {
        $names = $spec['names'] ?? [];
        $value = is_array($names) ? ($names[$key] ?? null) : null;
        if (!is_string($value) || $value === '') {
            throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '计划负载缺少派生命名', ['key' => $key]);
        }

        return $value;
    }
}
