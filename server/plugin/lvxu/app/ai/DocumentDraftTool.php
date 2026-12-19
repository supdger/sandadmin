<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\app\ai;

use plugin\lvxu\app\Permission;
use plugin\lvxu\app\service\CaseBookService;
use Sandadmin\Domain\Ai\AiToolContext;
use Sandadmin\Domain\Ai\AiToolHandler;

/** 生成诉讼文书草稿大纲；只把已查案件要素与模型提供的法规条目组织成结构，不冒充正式法律意见。 */
final readonly class DocumentDraftTool implements AiToolHandler
{
    private const TYPES = [
        'complaint' => '起诉状',
        'defense' => '答辩状',
        'agent_statement' => '代理词',
    ];

    public function __construct(private CaseBookService $cases = new CaseBookService())
    {
    }

    /**
     * @param array<string,mixed> $arguments
     * @return array<string,mixed>
     */
    #[Permission('文书大纲', 'lvxu:case:index')]
    public function handle(AiToolContext $context, array $arguments): array
    {
        $docketNo = $arguments['docket_no'] ?? '';
        $type = $arguments['document_type'] ?? '';
        $facts = $arguments['facts'] ?? '';
        $authorities = $arguments['authorities'] ?? [];
        if (!is_string($docketNo) || !is_string($type) || !isset(self::TYPES[$type]) || !is_string($facts) || !is_array($authorities)) {
            throw new \InvalidArgumentException('document draft arguments invalid');
        }
        $case = $this->cases->findCase($context->orgId, $docketNo);
        if ($case === null) {
            throw new \InvalidArgumentException('case not found');
        }
        $citations = [];
        foreach ($authorities as $index => $authority) {
            if (is_string($authority) && trim($authority) !== '') {
                $citations[] = ['index' => count($citations) + 1, 'text' => trim($authority)];
            }
        }
        $typeTitle = self::TYPES[$type];
        $caseTitle = self::caseText($case, 'title');
        $partyName = self::caseText($case, 'party_name');
        $cause = self::caseText($case, 'cause');
        $factText = trim($facts);
        $outline = match ($type) {
            'complaint' => [
                ['section' => 'caption', 'title' => '文首与当事人', 'content_items' => ['写明民事起诉状', '按案卷当事人信息列明原告、被告及联系方式']],
                ['section' => 'claims', 'title' => '诉讼请求', 'content_items' => ['围绕「' . $cause . '」列明给付、确认或行为请求', '逐项写清金额、计算方式与截止时间']],
                ['section' => 'facts', 'title' => '事实与理由', 'content_items' => [$factText !== '' ? $factText : '补充案件事实经过', '结合证据说明请求成立的事实链']],
                ['section' => 'authorities', 'title' => '法律依据', 'content_items' => $citations === [] ? ['补充检索到的法规条文并标注来源'] : array_map(static fn (array $item): string => '[' . $item['index'] . '] ' . $item['text'], $citations)],
                ['section' => 'evidence', 'title' => '证据清单', 'content_items' => ['列明证据名称、证明目的与原件/复印件状态']],
            ],
            'defense' => [
                ['section' => 'caption', 'title' => '文首与答辩人', 'content_items' => ['写明民事答辩状', '按案卷信息列明答辩人与被答辩人']],
                ['section' => 'position', 'title' => '答辩意见', 'content_items' => ['逐项回应原告诉讼请求', '明确认可、否认或需要原告举证的事项']],
                ['section' => 'facts', 'title' => '事实与理由', 'content_items' => [$factText !== '' ? $factText : '补充答辩事实经过', '围绕「' . $cause . '」说明抗辩事实']],
                ['section' => 'authorities', 'title' => '法律依据', 'content_items' => $citations === [] ? ['补充检索到的法规条文并标注来源'] : array_map(static fn (array $item): string => '[' . $item['index'] . '] ' . $item['text'], $citations)],
                ['section' => 'evidence', 'title' => '证据与举证安排', 'content_items' => ['列明反驳证据、证明目的与提交期限']],
            ],
            default => [
                ['section' => 'opening', 'title' => '开场与代理身份', 'content_items' => ['写明代理人身份与出庭依据', '概括代理意见核心结论']],
                ['section' => 'facts', 'title' => '案件事实整理', 'content_items' => [$factText !== '' ? $factText : '补充案件事实经过', '围绕「' . $caseTitle . '」归纳无争议与争议事实']],
                ['section' => 'analysis', 'title' => '法律分析', 'content_items' => ['围绕「' . $cause . '」逐项分析构成要件', '结合证据说明事实与法律适用之间的对应关系']],
                ['section' => 'authorities', 'title' => '法律依据', 'content_items' => $citations === [] ? ['补充检索到的法规条文并标注来源'] : array_map(static fn (array $item): string => '[' . $item['index'] . '] ' . $item['text'], $citations)],
                ['section' => 'closing', 'title' => '结尾意见', 'content_items' => ['请求合议庭采纳代理意见', '写明日期并由代理人签署']],
            ],
        };

        return [
            'document_type' => $type,
            'title' => $caseTitle . $typeTitle . '草稿大纲',
            'docket_no' => self::caseText($case, 'docket_no'),
            'party_name' => $partyName,
            'outline' => $outline,
            'citations' => $citations,
            'notice' => '本结果只是草稿大纲，正式提交前必须由承办律师核对事实、证据和现行法规。',
        ];
    }

    /** @param array<string,mixed> $case */
    private static function caseText(array $case, string $key): string
    {
        $value = $case[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    /** @return array<string,mixed> */
    public static function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'docket_no' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                'document_type' => ['type' => 'string', 'enum' => array_keys(self::TYPES)],
                'facts' => ['type' => 'string', 'maxLength' => 4000],
                'authorities' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 1000], 'maxItems' => 20],
            ],
            'required' => ['docket_no', 'document_type'],
            'additionalProperties' => false,
        ];
    }

    /** @return array<string,mixed> */
    public static function outputSchema(): array
    {
        $section = [
            'type' => 'object',
            'properties' => [
                'section' => ['type' => 'string'],
                'title' => ['type' => 'string'],
                'content_items' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
            'required' => ['section', 'title', 'content_items'],
            'additionalProperties' => false,
        ];
        $citation = [
            'type' => 'object',
            'properties' => ['index' => ['type' => 'integer', 'minimum' => 1], 'text' => ['type' => 'string']],
            'required' => ['index', 'text'],
            'additionalProperties' => false,
        ];

        return [
            'type' => 'object',
            'properties' => [
                'document_type' => ['type' => 'string', 'enum' => array_keys(self::TYPES)],
                'title' => ['type' => 'string'],
                'docket_no' => ['type' => 'string'],
                'party_name' => ['type' => 'string'],
                'outline' => ['type' => 'array', 'items' => $section],
                'citations' => ['type' => 'array', 'items' => $citation],
                'notice' => ['type' => 'string'],
            ],
            'required' => ['document_type', 'title', 'docket_no', 'party_name', 'outline', 'citations', 'notice'],
            'additionalProperties' => false,
        ];
    }
}
