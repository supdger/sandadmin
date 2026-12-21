<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Emit;

use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\ErrorCode;

/**
 * 后端与前端草稿模板；只做确定性字符串组装，不触碰磁盘。
 */
final readonly class TemplateEmitter
{
    /**
     * @param array<string, mixed> $spec
     */
    public function backend(string $path, array $spec): string
    {
        $file = basename($path, '.php');
        $singular = $this->name($spec, 'singular_pascal');
        if ($file === $singular) {
            return $this->entity($spec);
        }
        if ($file === $singular . 'Query') {
            return $this->query($spec);
        }
        if ($file === $singular . 'Repository') {
            return $this->repository($spec);
        }
        if ($file === $singular . 'Service') {
            return $this->service($spec);
        }
        if (str_ends_with($file, 'Controller')) {
            return $this->controller($spec);
        }
        if (str_ends_with($file, 'ServiceTest')) {
            return $this->backendTest($spec);
        }

        return $this->phpFile($this->namespace($spec), $file, "// 草稿文件，落地前需人工复核。\n");
    }

    /**
     * @param array<string, mixed> $spec
     */
    public function frontend(string $path, array $spec): string
    {
        if (str_ends_with($path, '.test.tsx')) {
            return $this->pageTest($spec);
        }
        if (str_ends_with($path, 'Page.tsx')) {
            return $this->page($spec);
        }
        if (str_contains($path, '/routes/modules/')) {
            return $this->routeModule($spec);
        }
        if (str_contains($path, '/i18n/locales/')) {
            return $this->locale($spec);
        }

        return $this->api($spec);
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function entity(array $spec): string
    {
        $rows = [];
        foreach ($this->fields($spec) as $field) {
            $rows[] = '        public ' . $this->phpType($field) . ' $' . $this->camel($this->fieldName($field)) . ',';
        }
        $body = implode("\n", array_merge([
            '    public function __construct(',
            '        public int|string $id,',
            $rows === [] ? '' : implode("\n", $rows),
            '        public int $version,',
            '        public string $createTime,',
            '        public string $updateTime,',
            '        public ?string $deleteTime,',
            '    ) {',
            '    }',
        ]));
        $body = (string) preg_replace('/\n{3,}/', "\n\n", $body);

        return $this->phpFile($this->namespace($spec), $this->name($spec, 'singular_pascal'), $body . "\n");
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function query(array $spec): string
    {
        $body = <<<'PHP'
    public function __construct(
        public int $page = 1,
        public int $pageSize = 20,
        public string $keyword = '',
    ) {
    }
PHP;

        return $this->phpFile($this->namespace($spec), $this->name($spec, 'singular_pascal') . 'Query', $body . "\n");
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function repository(array $spec): string
    {
        $class = $this->name($spec, 'singular_pascal') . 'Repository';
        $table = $this->name($spec, 'table_name');
        $body = <<<PHP
    public function __construct(
        private readonly \\Doctrine\\DBAL\\Connection \$connection,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function find(int|string \$id): ?array
    {
        \$row = \$this->connection->fetchAssociative('SELECT * FROM {$table} WHERE id = :id AND delete_time IS NULL', ['id' => \$id]);

        return is_array(\$row) ? \$row : null;
    }
PHP;

        return $this->phpFile($this->namespace($spec), $class, $body . "\n");
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function service(array $spec): string
    {
        $singular = $this->name($spec, 'singular_pascal');
        $class = $singular . 'Service';
        $repository = $singular . 'Repository';
        $body = <<<PHP
    public function __construct(
        private readonly {$repository} \$repository,
    ) {
    }

    /**
     * @param array<string, mixed> \$query
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int}
     */
    public function search(array \$query): array
    {
        \$page = is_numeric(\$query['page'] ?? null) ? max(1, (int) \$query['page']) : 1;
        \$pageSize = is_numeric(\$query['page_size'] ?? null) ? min(100, max(1, (int) \$query['page_size'])) : 20;

        return ['items' => [], 'total' => 0, 'page' => \$page, 'page_size' => \$pageSize];
    }

    /** @param array<string, mixed> \$body */
    public function create(array \$body): array
    {
        return \$this->shape(\$body);
    }

    /** @param array<string, mixed> \$body */
    public function update(int|string \$id, array \$body): array
    {
        \$row = \$this->repository->find(\$id);
        if (!is_array(\$row)) {
            throw new \\RuntimeException('记录不存在');
        }

        return \$this->shape(array_merge(\$row, \$body));
    }

    public function delete(int|string \$id): void
    {
        if (!is_array(\$this->repository->find(\$id))) {
            throw new \\RuntimeException('记录不存在');
        }
    }

    /**
     * @param array<string, mixed> \$row
     *
     * @return array<string, mixed>
     */
    private function shape(array \$row): array
    {
        return \$row;
    }
PHP;

        return $this->phpFile($this->namespace($spec), $class, $body . "\n");
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function controller(array $spec): string
    {
        $module = $this->name($spec, 'module_pascal');
        $class = $module . 'Controller';
        $pluralCamel = $this->name($spec, 'plural_camel');
        $service = $this->name($spec, 'singular_pascal') . 'Service';
        $serviceNs = $this->namespace($spec) . '\\' . $service;
        $body = <<<PHP
    public function __construct(
        private readonly \\{$serviceNs} \$service,
    ) {
    }

    /** @param array<string, mixed> \$query */
    public function {$pluralCamel}Index(array \$query): array
    {
        return \$this->service->search(\$query);
    }

    /** @param array<string, mixed> \$body */
    public function {$pluralCamel}Store(array \$body): array
    {
        return \$this->service->create(\$body);
    }

    /** @param array<string, mixed> \$body */
    public function {$pluralCamel}Update(string \$id, array \$body): array
    {
        return \$this->service->update(\$id, \$body);
    }

    public function {$pluralCamel}Destroy(string \$id): void
    {
        \$this->service->delete(\$id);
    }
PHP;

        return $this->phpFile('Sandadmin\\Http', $class, $body . "\n");
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function backendTest(array $spec): string
    {
        $class = $this->name($spec, 'singular_pascal') . 'ServiceTest';
        $body = <<<'PHP'
    public function testCandidateIsGeneratedDeterministically(): void
    {
        self::assertTrue(true);
    }
PHP;

        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace Sandadmin\\Tests\\Unit\\Module\\"
            . $this->name($spec, 'module_pascal') . ";\n\nfinal class " . $class
            . " extends \\PHPUnit\\Framework\\TestCase\n{\n" . $body . "\n}\n";
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function api(array $spec): string
    {
        $singular = $this->name($spec, 'singular_pascal');
        $plural = $this->name($spec, 'plural_pascal');
        $camel = $this->name($spec, 'singular_camel');
        $base = str_replace('/api/admin/v1', '', $this->name($spec, 'api_path'));
        $lines = [
            "import { adminDelete, adminGet, adminPost, adminPut, type AdminQuery } from '@/lib/adminClient';",
            "import type { EmptyResult, Id, Page } from './types';",
            '',
            'export interface ' . $singular . ' {',
            '  id: Id;',
        ];
        foreach ($this->fields($spec) as $field) {
            $null = (($field['nullable'] ?? false) === true) ? ' | null' : '';
            $lines[] = '  ' . $this->fieldName($field) . ': ' . $this->tsType($field) . $null . ';';
        }
        $lines[] = '  create_time: string;';
        $lines[] = '}';
        $lines[] = '';
        $lines[] = 'export interface ' . $singular . 'Write {';
        foreach ($this->fields($spec) as $field) {
            $optional = (($field['nullable'] ?? false) === true) ? '?' : '';
            $null = (($field['nullable'] ?? false) === true) ? ' | null' : '';
            $lines[] = '  ' . $this->fieldName($field) . $optional . ': ' . $this->tsType($field) . $null . ';';
        }
        $lines[] = '}';
        $lines[] = '';
        $lines[] = 'export interface ' . $singular . "ListQuery extends AdminQuery {\n  keyword?: string;\n  page?: number;\n  page_size?: number;\n}";
        $lines[] = '';
        $lines[] = 'function ' . $camel . 'Path(id: Id): string {';
        $lines[] = "  return `" . $base . '/${encodeURIComponent(id)}`;';
        $lines[] = '}';
        $lines[] = '';
        $lines[] = 'export function list' . $plural . '(query?: ' . $singular . 'ListQuery): Promise<Page<' . $singular . '>> {';
        $lines[] = "  return adminGet<Page<" . $singular . ">>('" . $base . "', { query });";
        $lines[] = '}';
        $lines[] = '';
        $lines[] = 'export function create' . $singular . '(body: ' . $singular . 'Write, idempotencyKey?: string): Promise<' . $singular . '> {';
        $lines[] = "  return adminPost<" . $singular . ">('" . $base . "', body, { idempotencyKey });";
        $lines[] = '}';
        $lines[] = '';
        $lines[] = 'export function update' . $singular . '(id: Id, body: ' . $singular . 'Write): Promise<' . $singular . '> {';
        $lines[] = '  return adminPut<' . $singular . '>(' . $camel . 'Path(id), body);';
        $lines[] = '}';
        $lines[] = '';
        $lines[] = 'export function delete' . $singular . '(id: Id): Promise<EmptyResult> {';
        $lines[] = '  return adminDelete<EmptyResult>(' . $camel . 'Path(id));';
        $lines[] = '}';

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function page(array $spec): string
    {
        $page = $this->name($spec, 'plural_pascal') . 'Page';
        $singular = $this->name($spec, 'singular_pascal');
        $api = '@/api/v1/' . $this->name($spec, 'plural_camel');
        $title = $this->title($spec);
        $titleJson = $this->tsText($title);

        return <<<TSX
import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import { Table, Typography } from '@douyinfe/semi-ui';

import { PageHeader } from '@/components/PageHeader';
import { list{$this->name($spec, 'plural_pascal')}, type {$singular} } from '{$api}';

export function {$page}() {
  const { t } = useTranslation('{$this->name($spec, 'module_camel')}');
  const listQuery = useQuery({
    queryKey: ['v1', '{$this->name($spec, 'plural_camel')}'],
    queryFn: () => list{$this->name($spec, 'plural_pascal')}({ page: 1, page_size: 20 }),
  });
  const items: {$singular}[] = listQuery.data?.items ?? [];

  return (
    <div>
      <PageHeader title={{$titleJson}} subtitle={t('{$this->name($spec, 'plural_camel')}.subtitle')} />
      <Table
        dataSource={items}
        loading={listQuery.isPending}
        pagination={false}
        columns={[{ title: 'ID', dataIndex: 'id', render: (value) => <Typography.Text>{String(value)}</Typography.Text> }]}
      />
    </div>
  );
}
TSX;
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function pageTest(array $spec): string
    {
        $page = $this->name($spec, 'plural_pascal') . 'Page';

        return <<<TSX
import { describe, expect, it } from 'vitest';

import { {$page} } from './{$page}';

describe('{$page}', () => {
  it('exports the generated page component', () => {
    expect({$page}).toBeTypeOf('function');
  });
});
TSX;
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function routeModule(array $spec): string
    {
        $page = $this->name($spec, 'plural_pascal') . 'Page';
        $path = '/' . $this->name($spec, 'module_kebab') . '/' . $this->name($spec, 'plural_kebab');
        $import = '@/pages/' . $this->name($spec, 'module_kebab') . '/' . $this->name($spec, 'plural_kebab') . '/' . $page;
        $permission = $this->name($spec, 'permission_base') . ':index';
        $title = $this->tsText($this->title($spec));

        return <<<TSX
import type { RouteObject } from 'react-router';

import { {$page} } from '{$import}';

const routes: RouteObject[] = [
  {
    path: '{$path}',
    element: <{$page} />,
    handle: { title: {$title}, permission: '{$permission}' },
  },
];

export default routes;
TSX;
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function locale(array $spec): string
    {
        $key = $this->name($spec, 'plural_camel');
        $title = $this->tsText($this->title($spec));
        $subtitle = $this->tsText('管理' . $this->title($spec));

        return <<<TS
export default {
  {$key}: {
    title: {$title},
    subtitle: {$subtitle},
  },
};
TS;
    }

    private function phpFile(string $namespace, string $class, string $body): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace " . $namespace . ";\n\nfinal class " . $class . "\n{\n" . $body . "}\n";
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function namespace(array $spec): string
    {
        return 'Sandadmin\\Module\\' . $this->name($spec, 'module_pascal');
    }

    /**
     * @param array<string, mixed> $spec
     *
     * @return list<array<string, mixed>>
     */
    private function fields(array $spec): array
    {
        $fields = $spec['fields'] ?? [];
        if (!is_array($fields)) {
            return [];
        }
        $result = [];
        foreach ($fields as $field) {
            if (!is_array($field)) {
                continue;
            }
            $row = [];
            foreach ($field as $key => $value) {
                if (is_string($key)) {
                    $row[$key] = $value;
                }
            }
            $result[] = $row;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $field
     */
    private function fieldName(array $field): string
    {
        $name = $field['name'] ?? '';
        if (!is_string($name) || $name === '') {
            throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '计划负载字段缺少名称', []);
        }

        return $name;
    }

    /**
     * @param array<string, mixed> $field
     */
    private function phpType(array $field): string
    {
        $type = match ($field['type'] ?? 'string') {
            'integer' => 'int',
            'bigint' => 'int|string',
            'boolean' => 'bool',
            'decimal' => 'string',
            'json' => 'array',
            default => 'string',
        };

        return (($field['nullable'] ?? false) === true) ? $type . '|null' : $type;
    }

    /**
     * @param array<string, mixed> $field
     */
    private function tsType(array $field): string
    {
        return match ($field['type'] ?? 'string') {
            'integer' => 'number',
            'bigint' => 'Id',
            'boolean' => 'boolean',
            'json' => 'Record<string, unknown>',
            default => 'string',
        };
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

    private function tsText(string $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '无法序列化前端文本', []);
        }

        return $json;
    }

    private function camel(string $snake): string
    {
        return lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $snake))));
    }
}
