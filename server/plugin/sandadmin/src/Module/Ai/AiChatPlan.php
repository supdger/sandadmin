<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\Ai\AiAgentSpec;
use Sandadmin\Domain\Ai\AiToolPolicy;
use Sandadmin\Domain\Ai\AiToolSpec;

/**
 * 一次流式对话的服务端执行计划：Agent、交给模型的工具清单（已按操作人权限裁剪）、
 * 生效模型与输出上限。工具清单只决定模型「看得到」什么，真正执行仍由沙箱按 policy 逐次复核。
 */
final readonly class AiChatPlan
{
    /** @var list<AiToolSpec> */
    public array $tools;

    /** @param list<AiToolSpec> $tools */
    public function __construct(
        public AiAgentSpec $agent,
        array $tools,
        public string $model,
    ) {
        $this->tools = $tools;
    }

    public function policy(): AiToolPolicy
    {
        return AiToolPolicy::forAgent($this->agent);
    }

    public function systemPrompt(): string
    {
        $prompt = $this->agent->systemPrompt;
        if ($this->agent->knowledgeScopes !== [] && in_array('knowledge_search', $this->agent->tools, true)) {
            $prompt .= "\n\n" . ErrorText::detail('ai_knowledge_citation_instruction');
        }

        return $prompt;
    }

    /** @return list<array{name:string,description:string,parameters:array<string,mixed>}> */
    public function toolDefinitions(): array
    {
        $definitions = [];
        foreach ($this->tools as $tool) {
            $definitions[] = ['name' => $tool->name, 'description' => $tool->description, 'parameters' => $tool->inputSchema];
        }

        return $definitions;
    }
}
