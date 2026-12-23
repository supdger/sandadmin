<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Mcp\Dev;

/** MCP Resources：对外只读暴露 1.x 开发规范、契约样例和写入边界。 */
final class ResourceRegistry
{
    private const MAX_TEXT_BYTES = 200000;

    public function __construct(private readonly string $repoRoot)
    {
    }

    /** @return list<array{uri: string, name: string, description: string, mimeType: string}> */
    public function list(): array
    {
        return [
            [
                'uri' => 'sanddev://spec/agents',
                'name' => 'SandAdmin 1.x 项目硬规矩',
                'description' => '仓库根 AGENTS.md：目录、测试、分支和许可证硬规矩',
                'mimeType' => 'text/markdown',
            ],
            [
                'uri' => 'sanddev://spec/api-conventions',
                'name' => '接口契约通用约定',
                'description' => '响应信封、权限码、菜单、错误码、生成物纪律',
                'mimeType' => 'text/markdown',
            ],
            [
                'uri' => 'sanddev://spec/contract-sample',
                'name' => 'OpenAPI 契约样例',
                'description' => 'contract/openapi.yaml 前段与 x- 扩展样例，供建模前对齐形状',
                'mimeType' => 'text/yaml',
            ],
            [
                'uri' => 'sanddev://spec/generated-manual-boundary',
                'name' => '生成区与手写区边界',
                'description' => '哪些文件只能由生成链写，哪些文件必须由人维护',
                'mimeType' => 'text/markdown',
            ],
        ];
    }

    /** @return array{uri: string, mimeType: string, text: string} */
    public function read(string $uri): array
    {
        return match ($uri) {
            'sanddev://spec/agents' => $this->fileResource($uri, 'AGENTS.md', 'text/markdown'),
            'sanddev://spec/api-conventions' => $this->fileResource($uri, 'contract/api-conventions.md', 'text/markdown'),
            'sanddev://spec/contract-sample' => $this->fileResource($uri, 'contract/openapi.yaml', 'text/yaml'),
            'sanddev://spec/generated-manual-boundary' => [
                'uri' => $uri,
                'mimeType' => 'text/markdown',
                'text' => $this->boundaryText(),
            ],
            default => throw new \InvalidArgumentException('未知资源：' . $uri),
        };
    }

    /** @return array{uri: string, mimeType: string, text: string} */
    private function fileResource(string $uri, string $relativePath, string $mimeType): array
    {
        $file = rtrim($this->repoRoot, '/') . '/' . $relativePath;
        $content = is_file($file) ? file_get_contents($file, false, null, 0, self::MAX_TEXT_BYTES + 1) : false;
        if (!is_string($content)) {
            throw new \InvalidArgumentException('资源文件不可读：' . $relativePath);
        }
        $truncated = strlen($content) > self::MAX_TEXT_BYTES;
        if ($truncated) {
            $content = substr($content, 0, self::MAX_TEXT_BYTES) . "\n\n[内容过长，已按 MCP 资源上限截断]\n";
        }

        return ['uri' => $uri, 'mimeType' => $mimeType, 'text' => $content];
    }

    private function boundaryText(): string
    {
        $generatedLines = '';
        foreach (GeneratedZonePolicy::publicPatterns() as $pattern) {
            if (str_starts_with($pattern, '新编号迁移文件')) {
                $generatedLines .= '- ' . $pattern . "\n";
            } else {
                $generatedLines .= '- `' . $pattern . '`' . "\n";
            }
        }

        return <<<Markdown
# SandAdmin 1.x 生成区 / 手写区边界

## 生成区（只能由受控生成链写）

{$generatedLines}
这些文件通常带有 `<contract-generated>` 或 `.generated.` 标记。外部 Agent 不得直接手改。

## 手写区（人按正常开发流程维护）

- `contract/openapi.yaml`、`contract/api-conventions.md` 等契约源文件
- 业务控制器、服务、仓储、页面组件和 handwritten 测试
- `server/config/route.php`、数据库配置、Composer 配置
- 文档、发布脚本和门禁配置

## 落盘安全闸

1. Agent 只能产出蓝图，不得自行确认落盘。
2. 首次写入前必须用 `DevWriteGuard::registerExecution()` 持久化登记计划。
3. 每个生成文件以 sha256 入账；登记后或上次生成后发生人工修改即中止。
4. 共享生成物与迁移命名空间使用本地 `flock` 文件锁，锁竞争即失败，不排队偷写。
5. 确认落盘只能由人类在确认台完成；本 MCP 不提供 AI 自批落盘工具。
Markdown;
    }

}
