<?php

declare(strict_types=1);

namespace {{NAMESPACE}};

/**
 * SandAI 扩展声明骨架。这里只返回不可变声明，不在加载时连接模型、
 * 读写数据库或注册运行态；宿主与 SandAI 安装流程按这些声明完成登记。
 */
final class AiExtension
{
    /** @return list<array<string, mixed>> */
    public function registerTools(): array
    {
        return [
            [
                'name' => 'sand_{{PLUGIN_STEM}}_record_search',
                'tier' => 'read',
                'permission' => '{{PERMISSION}}',
                'title' => '查询示例记录',
                'description' => '按关键词查询本插件的示例记录；只读、不修改业务数据。',
                'input' => [
                    'type' => 'object',
                    'properties' => [
                        'keyword' => ['type' => 'string', 'maxLength' => 128],
                    ],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    public function registerAgents(): array
    {
        return [
            [
                'code' => '{{PLUGIN_CODE}}-assistant',
                'name' => '{{PLUGIN_TITLE_PHP}}助手',
                'model' => '',
                'instructions' => '只回答本插件授权范围内的数据问题；引用知识库时给出来源。',
                'tools' => ['sand_{{PLUGIN_STEM}}_record_search'],
                'review_required' => true,
                'max_output_tokens' => 2048,
                'knowledge_scopes' => ['{{PLUGIN_CODE}}-docs'],
                'context_turn_limit' => 2,
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    public function registerKnowledgeScopes(): array
    {
        return [
            [
                'code' => '{{PLUGIN_CODE}}-docs',
                'name' => '{{PLUGIN_TITLE_PHP}}知识库',
                'scope' => 'private',
                'permission' => '{{PERMISSION}}',
                'data_class' => 'internal',
                'description' => '本插件私有文档与业务说明的默认知识库作用域。',
            ],
        ];
    }
}
