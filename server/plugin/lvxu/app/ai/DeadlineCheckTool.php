<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\app\ai;

use plugin\lvxu\app\Permission;
use plugin\lvxu\app\service\CaseBookService;
use Sandadmin\Domain\Ai\AiToolContext;
use Sandadmin\Domain\Ai\AiToolHandler;

/** 查询近期举证、开庭、上诉期限；只读案件表，不生成或修改任何数据。 */
final readonly class DeadlineCheckTool implements AiToolHandler
{
    public function __construct(private CaseBookService $cases = new CaseBookService())
    {
    }

    /**
     * @param array<string,mixed> $arguments
     * @return array{items:list<array<string,mixed>>}
     */
    #[Permission('期限检查', 'lvxu:case:index')]
    public function handle(AiToolContext $context, array $arguments): array
    {
        $days = $arguments['days'] ?? 30;
        $docketNo = $arguments['docket_no'] ?? null;
        if (!is_int($days) || $days < 1 || $days > 90 || ($docketNo !== null && !is_string($docketNo))) {
            throw new \InvalidArgumentException('deadline check arguments invalid');
        }

        return ['items' => $this->cases->upcoming($context->orgId, $days, is_string($docketNo) ? $docketNo : null)];
    }

    /** @return array<string,mixed> */
    public static function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 90],
                'docket_no' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
            ],
            'required' => [],
            'additionalProperties' => false,
        ];
    }

    /** @return array<string,mixed> */
    public static function outputSchema(): array
    {
        $item = [
            'type' => 'object',
            'properties' => [
                'case_id' => ['type' => 'string'],
                'docket_no' => ['type' => 'string'],
                'title' => ['type' => 'string'],
                'party_name' => ['type' => 'string'],
                'deadline_type' => ['type' => 'string', 'enum' => ['evidence', 'hearing', 'appeal']],
                'due_date' => ['type' => 'string'],
                'days_left' => ['type' => 'integer', 'minimum' => 0],
                'stage' => ['type' => 'string'],
                'state' => ['type' => 'string'],
            ],
            'required' => ['case_id', 'docket_no', 'title', 'party_name', 'deadline_type', 'due_date', 'days_left', 'stage', 'state'],
            'additionalProperties' => false,
        ];

        return [
            'type' => 'object',
            'properties' => ['items' => ['type' => 'array', 'items' => $item]],
            'required' => ['items'],
            'additionalProperties' => false,
        ];
    }
}
