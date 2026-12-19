<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\app\ai;

use plugin\lvxu\app\Permission;
use plugin\lvxu\app\service\CaseBookService;
use Sandadmin\Domain\Ai\AiToolContext;
use Sandadmin\Domain\Ai\AiToolHandler;

/** 按案号读取案卷摘要；只接受沙箱已通过 Schema 的参数。 */
final readonly class CaseLookupTool implements AiToolHandler
{
    public function __construct(private CaseBookService $cases = new CaseBookService())
    {
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array{case_no:string,found:bool,title:string,party_name:string,summary:string,stage:string}
     */
    #[Permission('案卷查询', 'lvxu:case:index')]
    public function handle(AiToolContext $context, array $arguments): array
    {
        $caseNo = $arguments['case_no'] ?? '';
        if (!is_string($caseNo)) {
            throw new \InvalidArgumentException('case_no 必须是字符串');
        }

        return $this->cases->lookup($caseNo);
    }

    /** @return array<string, mixed> */
    public static function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'case_no' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
            ],
            'required' => ['case_no'],
            'additionalProperties' => false,
        ];
    }

    /** @return array<string, mixed> */
    public static function outputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'case_no' => ['type' => 'string'],
                'found' => ['type' => 'boolean'],
                'title' => ['type' => 'string'],
                'party_name' => ['type' => 'string'],
                'summary' => ['type' => 'string'],
                'stage' => ['type' => 'string'],
            ],
            'required' => ['case_no', 'found', 'title', 'party_name', 'summary', 'stage'],
            'additionalProperties' => false,
        ];
    }
}
