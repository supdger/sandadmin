<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai\Tool;

use Sandadmin\Domain\Ai\AiKnowledgeQuery;
use Sandadmin\Domain\Ai\AiToolContext;
use Sandadmin\Domain\Ai\AiToolHandler;
use Sandadmin\Module\Ai\AiKnowledgeService;

/**
 * 知识库检索工具：作用域只取服务端 Agent 定义下发的 knowledgeScopes，模型给出的 scope
 * 只能在其中再收窄；Agent 没有作用域时直接拒绝，不会退化成全组织检索。
 */
final readonly class KnowledgeSearchTool implements AiToolHandler
{
    public const NAME = 'knowledge_search';
    private const DEFAULT_LIMIT = 5;
    private const MAX_LIMIT = 10;

    public function __construct(private AiKnowledgeService $knowledge)
    {
    }

    public function handle(AiToolContext $context, array $arguments): array
    {
        $scopes = $context->knowledgeScopes;
        $scope = $arguments['scope'] ?? null;
        if (is_string($scope) && $scope !== '') {
            if (!in_array($scope, $scopes, true)) {
                throw new \InvalidArgumentException('knowledge scope not granted to agent');
            }
            $scopes = [$scope];
        }
        if ($scopes === []) {
            throw new \InvalidArgumentException('agent has no knowledge scope');
        }
        $text = $arguments['query'] ?? null;
        $limit = $arguments['limit'] ?? self::DEFAULT_LIMIT;
        if (!is_string($text) || !is_int($limit)) {
            throw new \InvalidArgumentException('knowledge search arguments invalid');
        }
        $hits = $this->knowledge->search(new AiKnowledgeQuery($context->orgId, $scopes, $text, min($limit, self::MAX_LIMIT)));

        return ['hits' => AiKnowledgeService::citations($hits)];
    }

    /** @return array<string, mixed> */
    public static function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'minLength' => 1, 'maxLength' => AiKnowledgeQuery::MAX_TEXT_CHARS],
                'scope' => ['type' => 'string', 'maxLength' => 64],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT],
            ],
            'required' => ['query'],
            'additionalProperties' => false,
        ];
    }

    /** @return array<string, mixed> */
    public static function outputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'hits' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'index' => ['type' => 'integer', 'minimum' => 1],
                            'title' => ['type' => 'string'],
                            'source_uri' => ['type' => 'string'],
                            'snippet' => ['type' => 'string'],
                            'score' => ['type' => 'number', 'minimum' => 0],
                            'collection_id' => ['type' => 'string'],
                            'document_id' => ['type' => 'string'],
                            'chunk_id' => ['type' => 'string'],
                            'engine' => ['type' => 'string'],
                        ],
                        'required' => ['index', 'title', 'source_uri', 'snippet', 'score', 'collection_id', 'document_id', 'chunk_id', 'engine'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['hits'],
            'additionalProperties' => false,
        ];
    }
}
