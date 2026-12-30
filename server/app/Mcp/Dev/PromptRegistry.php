<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Mcp\Dev;

/** MCP Prompts：标准「先探查、再蓝图、再预检、人确认」引导模板。 */
final class PromptRegistry
{
    /** @return list<array{name: string, description: string, arguments: list<array{name: string, description: string, required: bool}>}> */
    public function list(): array
    {
        return [
            [
                'name' => 'sand_dev_blueprint_flow',
                'description' => 'SandAdmin 1.x 开发蓝图标准流程：先探查 -> 出蓝图 -> 预检 -> 网页确认 -> 落盘校验',
                'arguments' => [
                    [
                        'name' => 'goal',
                        'description' => '想实现的业务目标或改动范围',
                        'required' => true,
                    ],
                ],
            ],
        ];
    }

    /**
     * @param array<string, string> $arguments
     *
     * @return array{description: string, messages: list<array{role: string, content: array{type: string, text: string}}>}
     */
    public function get(string $name, array $arguments): array
    {
        if ($name !== 'sand_dev_blueprint_flow') {
            throw new \InvalidArgumentException('未知提示词：' . $name);
        }
        $goal = trim($arguments['goal'] ?? '');
        if ($goal === '') {
            throw new \InvalidArgumentException('goal 必填');
        }
        $text = <<<TEXT
你是接入 SandAdmin 1.x 仓库的外部开发 Agent。目标：{$goal}

严格按下面顺序工作，不得跳步：

1. 先探查：调用 `sand_dev_inspect_project`、`sand_dev_inspect_schema`、`sand_dev_inspect_conventions`，并读取资源 `sanddev://spec/generated-manual-boundary`。在蓝图里明确引用你看到的现状，禁止凭猜测设计。
2. 出蓝图：只输出结构化蓝图，不直接改文件。蓝图逐项列出目标文件、文件性质（生成区/手写区/新增迁移）、变更摘要、测试、风险和回滚边界；如果目标落在手写区，标注“需人工编辑”，不要伪装成生成写入。
3. 预检：检查是否误写生成区外文件、是否覆盖已落盘迁移、是否缺双库迁移和回退脚本、是否缺 PHPUnit/PHPStan 验证计划。预检报错时先修蓝图，不得绕过。
4. 网页确认：把蓝图交给人类确认台。你没有自批落盘能力，也不要请求或制造这种能力。
5. 落盘校验：人确认后才允许执行登记过的生成写入；若 `DevWriteGuard` 报人工修改、哈希不一致、锁竞争或迁移不可覆盖，立即中止，把差异路径和安全提示交回人类。

全程遵守：不改生产环境，不执行任意 SQL，不读取或输出密钥，不手改生成区。
TEXT;

        return [
            'description' => 'SandAdmin 1.x 开发蓝图标准流程',
            'messages' => [
                [
                    'role' => 'user',
                    'content' => [
                        'type' => 'text',
                        'text' => $text,
                    ],
                ],
            ],
        ];
    }
}
