<?php

declare(strict_types=1);

namespace {{NAMESPACE}};

use Sandadmin\Domain\Ai\AiAgentSpec;
use Sandadmin\Domain\Ai\AiExtension as AiExtensionContract;
use Sandadmin\Domain\Ai\AiExtensionRegistrar;
use Sandadmin\Domain\Ai\AiToolSpec;
use Sandadmin\Domain\Ai\AiToolTier;

/**
 * SandAI 扩展声明骨架。这里只登记不可变声明，不在加载时连接模型、
 * 读写数据库或注册运行态；宿主每次装配 AI 模块都会重新调用。
 */
final class AiExtension implements AiExtensionContract
{
    public function pluginCode(): string
    {
        return '{{PLUGIN_CODE}}';
    }

    public function register(AiExtensionRegistrar $registrar): void
    {
        $registrar->tool(new AiToolSpec(
            'sand_{{PLUGIN_STEM}}_record_search',
            '查询示例记录',
            AiToolTier::Read,
            '{{PERMISSION}}',
            [
                'type' => 'object',
                'properties' => [
                    'keyword' => ['type' => 'string', 'maxLength' => 128],
                ],
                'additionalProperties' => false,
            ],
            null,
            new RecordSearchTool(),
            null,
            'sand_{{PLUGIN_STEM}}',
            '按关键词查询本插件的示例记录；只读、不修改业务数据。',
        ));
        $registrar->agent(new AiAgentSpec(
            'sand_{{PLUGIN_STEM}}.assistant',
            '{{PLUGIN_TITLE}}助手',
            '只回答本插件授权范围内的数据问题。',
            ['sand_{{PLUGIN_STEM}}_record_search'],
            '{{PERMISSION}}',
            AiToolTier::Read,
            null,
            2048,
        ));
    }
}
