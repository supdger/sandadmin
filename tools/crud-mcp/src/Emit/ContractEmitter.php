<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Emit;

use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\ErrorCode;

/**
 * OpenAPI 结构化契约片段与整文合并发射器。
 */
final readonly class ContractEmitter
{
    /**
     * @param array<string, mixed> $spec
     */
    public function apply(string $source, array $spec, string $mode): string
    {
        if ($mode !== 'create') {
            return $this->applyExtend($source, $spec);
        }
        $apiPath = $this->name($spec, 'api_path');
        if (preg_match('/^  ' . preg_quote($apiPath, '/') . ':\s*$/m', $source) === 1) {
            return $source;
        }

        $output = $this->insertOnce($source, "x-sidebar-menus:\n", $this->treeBlock($spec));
        $output = $this->insertOnce($output, "x-admin-permissions:\n", $this->sidebarLine($spec));
        $output = $this->insertOnce($output, "components:\n", $this->pathsBlock($spec));

        return $output;
    }

    /**
     * 扩展模式只按缩进与 operationId 锚点补缺失请求字段；找不到精确锚点时保持原样。
     *
     * @param array<string, mixed> $spec
     */
    private function applyExtend(string $source, array $spec): string
    {
        $pluralCamel = $this->name($spec, 'plural_camel');
        $operations = [$pluralCamel . 'Store', $pluralCamel . 'Update'];
        $positions = [];
        foreach ($operations as $operation) {
            $offset = strpos($source, 'operationId: ' . $operation);
            if ($offset !== false) {
                $positions[$offset] = $operation;
            }
        }
        if ($positions === []) {
            return $source;
        }
        krsort($positions, SORT_NUMERIC);

        $output = $source;
        foreach ($positions as $operation) {
            $output = $this->extendOperation($output, $operation, $spec);
        }

        return $output;
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function extendOperation(string $source, string $operation, array $spec): string
    {
        $operationOffset = strpos($source, 'operationId: ' . $operation);
        if ($operationOffset === false) {
            return $source;
        }
        $responseOffset = strpos($source, "
      responses:", $operationOffset);
        if ($responseOffset === false) {
            return $source;
        }
        $block = substr($source, $operationOffset, $responseOffset - $operationOffset);
        $propertiesOffset = strpos($block, "              properties:
");
        $requiredOffset = strpos($block, "
              required:");
        if ($propertiesOffset === false || $requiredOffset === false || $requiredOffset <= $propertiesOffset) {
            return $source;
        }

        $propertiesEnd = $requiredOffset + 1;
        $properties = substr($block, $propertiesOffset, $propertiesEnd - $propertiesOffset);
        $missing = $this->missingFields($spec);
        $insert = '';
        foreach ($this->fields($spec) as $field) {
            $name = $this->fieldName($field);
            if ($missing !== [] && !in_array($name, $missing, true)) {
                continue;
            }
            if (preg_match('/^ {16}' . preg_quote($name, '/') . ':/m', $properties . $insert) === 1) {
                continue;
            }
            $type = $this->openApiType(is_string($field['type'] ?? null) ? $field['type'] : 'string');
            $comment = is_string($field['comment'] ?? null) ? ', description: ' . $this->yamlText($field['comment']) : '';
            $insert .= '                ' . $name . ': {' . $type . $comment . "}
";
        }
        if ($insert === '') {
            return $source;
        }

        $mergedBlock = substr($block, 0, $propertiesEnd) . $insert . substr($block, $propertiesEnd);
        $mergedBlock = $this->extendRequired($mergedBlock, $spec, $missing);

        return substr($source, 0, $operationOffset) . $mergedBlock . substr($source, $responseOffset);
    }

    /**
     * @param array<string, mixed> $spec
     * @param list<string>          $missing
     */
    private function extendRequired(string $block, array $spec, array $missing): string
    {
        if (preg_match('/^(              required: \[)([^\]]*)(\])$/m', $block, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return $block;
        }
        $requiredText = $match[2][0];
        $required = [];
        foreach (explode(',', $requiredText) as $item) {
            $name = trim($item);
            if ($name !== '') {
                $required[] = $name;
            }
        }
        foreach ($this->fields($spec) as $field) {
            $name = $this->fieldName($field);
            if ($missing !== [] && !in_array($name, $missing, true)) {
                continue;
            }
            if (($field['nullable'] ?? false) !== true && !in_array($name, $required, true)) {
                $required[] = $name;
            }
        }
        $line = $match[1][0] . implode(', ', $required) . $match[3][0];
        $offset = $match[0][1];
        $length = strlen($match[0][0]);

        return substr($block, 0, $offset) . $line . substr($block, $offset + $length);
    }

    /**
     * @param array<string, mixed> $spec
     *
     * @return list<string>
     */
    private function missingFields(array $spec): array
    {
        $raw = $spec['missing_fields'] ?? [];
        if (!is_array($raw)) {
            return [];
        }
        $result = [];
        foreach ($raw as $name) {
            if (is_string($name)) {
                $result[] = $name;
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    public function fragment(array $spec, string $mode): array
    {
        return [
            'mode' => $mode,
            'api_path' => $this->name($spec, 'api_path'),
            'permission_base' => $this->name($spec, 'permission_base'),
            'operations' => $mode === 'create' ? ['index', 'store', 'update', 'destroy'] : ['extend_schema'],
            'fields' => $spec['fields'] ?? [],
        ];
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function treeBlock(array $spec): string
    {
        $lines = [
            '  - group_key: ' . $this->name($spec, 'module'),
            '    group_title: ' . $this->yamlText($this->title($spec)),
            '    menu_key: ' . $this->name($spec, 'permission_base'),
            '    title: ' . $this->yamlText($this->title($spec)),
            '    actions:',
        ];
        foreach ($this->actions($spec) as $action) {
            $lines[] = '      - {action: ' . $action . ', label: ' . $this->actionLabel($action) . '}';
        }

        return implode("\n", $lines) . "\n\n";
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function sidebarLine(array $spec): string
    {
        $path = '/' . $this->name($spec, 'module_kebab') . '/' . $this->name($spec, 'plural_kebab');

        return '  - {key: ' . $this->name($spec, 'permission_base') . ', title: ' . $this->yamlText($this->title($spec))
            . ', icon: table, path: ' . $path . "}\n\n";
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function pathsBlock(array $spec): string
    {
        $apiPath = $this->name($spec, 'api_path');
        $itemPath = $apiPath . '/{' . $this->name($spec, 'singular_snake') . '_id}';
        $controller = 'Sandadmin\\Http\\' . $this->name($spec, 'module_pascal') . 'Controller';
        $pluralCamel = $this->name($spec, 'plural_camel');
        $permission = $this->name($spec, 'permission_base');
        $singularParam = $this->name($spec, 'singular_snake') . '_id';
        $title = $this->title($spec);
        $tag = $this->name($spec, 'module');

        return '  ' . $apiPath . ":\n"
            . "    get:\n"
            . '      operationId: ' . $pluralCamel . "Index\n"
            . '      summary: ' . $this->yamlText($title . '列表') . "\n"
            . '      tags: [' . $tag . "]\n"
            . "      x-handler: '" . $controller . '::' . $pluralCamel . "Index'\n"
            . '      x-permission: ' . $permission . ":index\n"
            . "      responses: {'200': {description: 契约信封}}\n"
            . "    post:\n"
            . '      operationId: ' . $pluralCamel . "Store\n"
            . '      summary: ' . $this->yamlText('新建' . $title) . "\n"
            . '      tags: [' . $tag . "]\n"
            . "      x-handler: '" . $controller . '::' . $pluralCamel . "Store'\n"
            . '      x-permission: ' . $permission . ":create\n"
            . "      x-error-codes: [IDEMPOTENCY_KEY_REUSED]\n"
            . $this->requestBody($spec, false)
            . "      responses: {'200': {description: 契约信封}}\n"
            . '  ' . $itemPath . ":\n"
            . "    put:\n"
            . '      operationId: ' . $pluralCamel . "Update\n"
            . '      summary: ' . $this->yamlText('编辑' . $title) . "\n"
            . '      tags: [' . $tag . "]\n"
            . "      x-handler: '" . $controller . '::' . $pluralCamel . "Update'\n"
            . '      x-permission: ' . $permission . ":update\n"
            . "      x-error-codes: [NOT_FOUND, STALE_VERSION]\n"
            . '      parameters:' . "\n"
            . '        - {name: ' . $singularParam . ', in: path, required: true, schema: {type: string}}' . "\n"
            . $this->requestBody($spec, true)
            . "      responses: {'200': {description: 契约信封}}\n"
            . "    delete:\n"
            . '      operationId: ' . $pluralCamel . "Destroy\n"
            . '      summary: ' . $this->yamlText('删除' . $title) . "\n"
            . '      tags: [' . $tag . "]\n"
            . "      x-handler: '" . $controller . '::' . $pluralCamel . "Destroy'\n"
            . '      x-permission: ' . $permission . ":delete\n"
            . "      x-error-codes: [NOT_FOUND, STALE_VERSION]\n"
            . '      parameters:' . "\n"
            . '        - {name: ' . $singularParam . ', in: path, required: true, schema: {type: string}}' . "\n"
            . "      responses: {'200': {description: 契约信封}}\n\n";
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function requestBody(array $spec, bool $withVersion): string
    {
        $lines = [
            '      requestBody:',
            '        required: true',
            '        content:',
            '          application/json:',
            '            schema:',
            '              type: object',
            '              properties:',
        ];
        if ($withVersion) {
            $lines[] = '                version: {type: integer, minimum: 1, description: 当前业务版本}';
        }
        $required = [];
        foreach ($this->fields($spec) as $field) {
            $name = $this->fieldName($field);
            $type = $this->openApiType(is_string($field['type'] ?? null) ? $field['type'] : 'string');
            $comment = is_string($field['comment'] ?? null) ? ', description: ' . $this->yamlText($field['comment']) : '';
            $lines[] = '                ' . $name . ': {' . $type . $comment . '}';
            if (($field['nullable'] ?? false) !== true) {
                $required[] = $name;
            }
        }
        if ($withVersion) {
            array_unshift($required, 'version');
        }
        $lines[] = '              required: [' . implode(', ', $required) . ']';
        $lines[] = '              additionalProperties: false';

        return implode("\n", $lines) . "\n";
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

    private function yamlText(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    private function openApiType(string $type): string
    {
        return match ($type) {
            'string' => 'type: string',
            'integer' => 'type: integer',
            'bigint' => "type: string, x-wire-type: 'bigint-string'",
            'boolean' => 'type: boolean',
            'decimal' => "type: string, x-wire-type: 'decimal-string'",
            'text' => 'type: string',
            'date' => 'type: string, format: date',
            'timestamp' => 'type: string, format: date-time',
            'json' => 'type: object',
            default => 'type: string',
        };
    }

    private function insertOnce(string $source, string $marker, string $block): string
    {
        $offset = strpos($source, $marker);
        if ($offset === false) {
            throw new CrudMcpException(
                ErrorCode::INVALID_ARGUMENT,
                '契约锚点不存在，拒绝盲目拼接',
                ['marker' => trim($marker)],
            );
        }
        if (substr_count($source, $marker) !== 1) {
            throw new CrudMcpException(
                ErrorCode::INVALID_ARGUMENT,
                '契约锚点不唯一，拒绝歧义替换',
                ['marker' => trim($marker)],
            );
        }

        return substr($source, 0, $offset) . $block . substr($source, $offset);
    }

    /**
     * @param array<string, mixed> $spec
     *
     * @return list<string>
     */
    private function actions(array $spec): array
    {
        $actions = $spec['actions'] ?? ['index', 'create', 'update', 'delete'];
        if (!is_array($actions)) {
            return ['index', 'create', 'update', 'delete'];
        }
        $result = [];
        foreach ($actions as $action) {
            if (is_string($action)) {
                $result[] = $action;
            }
        }

        return $result === [] ? ['index', 'create', 'update', 'delete'] : $result;
    }

    private function actionLabel(string $action): string
    {
        return match ($action) {
            'index' => '查看',
            'create' => '添加',
            'update' => '编辑',
            'delete' => '删除',
            default => '操作',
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
}
