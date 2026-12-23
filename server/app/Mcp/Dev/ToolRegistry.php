<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Mcp\Dev;

/** 显式登记的只读开发探针工具；不运行期扫描、不暴露写入工具。 */
final class ToolRegistry
{
    public function __construct(
        private readonly ProjectInspector $projectInspector,
        private readonly SchemaInspector $schemaInspector,
        private readonly ConventionInspector $conventionInspector,
    ) {
    }

    /** @return list<array{name: string, description: string, inputSchema: array<string, mixed>}> */
    public function list(): array
    {
        $emptySchema = [
            'type' => 'object',
            'properties' => new \stdClass(),
            'additionalProperties' => false,
        ];

        return [
            [
                'name' => 'sand_dev_inspect_project',
                'description' => '只读返回当前 1.x 目录规范、双库配置摘要、已有模块与路由列表',
                'inputSchema' => $emptySchema,
            ],
            [
                'name' => 'sand_dev_inspect_schema',
                'description' => '只读读取现有迁移目录与表结构摘要；不连接数据库、不执行任意 SQL',
                'inputSchema' => $emptySchema,
            ],
            [
                'name' => 'sand_dev_inspect_conventions',
                'description' => '只读返回 1.x 权限码、字典、菜单、生成区/手写区规范',
                'inputSchema' => $emptySchema,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    public function call(string $name, array $arguments): array
    {
        if ($arguments !== []) {
            throw new \InvalidArgumentException('该探针不接收参数');
        }

        return match ($name) {
            'sand_dev_inspect_project' => $this->projectInspector->inspect(),
            'sand_dev_inspect_schema' => $this->schemaInspector->inspect(),
            'sand_dev_inspect_conventions' => $this->conventionInspector->inspect(),
            default => throw new \InvalidArgumentException('未知工具：' . $name),
        };
    }
}
