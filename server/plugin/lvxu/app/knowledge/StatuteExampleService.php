<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\app\knowledge;

use Sandadmin\Domain\Ai\AiKnowledgeDocument;
use Sandadmin\Domain\Ai\AiKnowledgeQuery;
use Sandadmin\Module\Ai\AiKnowledgeService;

/** 民法典示例知识库初始化与检索；所有集合与检索都按组织号隔离。 */
final readonly class StatuteExampleService
{
    private const SCOPE = 'lvxu:statute';
    private const COLLECTION = 'civil_code_example';

    public function __construct(private AiKnowledgeService $knowledge)
    {
    }

    /** @return array{collection_id:int,documents:int} */
    public function seed(int $orgId): array
    {
        if ($orgId < 1) {
            throw new \InvalidArgumentException('组织号必须是正整数');
        }
        $collection = $this->knowledge->ensureCollection($orgId, self::SCOPE, self::COLLECTION, '民法典示例');
        foreach (self::documents() as $document) {
            $this->knowledge->upsertDocument($orgId, $collection->id, $document);
        }

        return ['collection_id' => $collection->id, 'documents' => count(self::documents())];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function searchCitations(int $orgId, string $text, int $limit = 5): array
    {
        $hits = $this->knowledge->search(new AiKnowledgeQuery($orgId, [self::SCOPE], $text, $limit));

        return AiKnowledgeService::citations($hits);
    }

    /** @return list<AiKnowledgeDocument> */
    private static function documents(): array
    {
        return [
            new AiKnowledgeDocument(
                'civil-188',
                '《中华人民共和国民法典》第一百八十八条',
                '向人民法院请求保护民事权利的诉讼时效期间为三年。法律另有规定的，依照其规定。诉讼时效期间自权利人知道或者应当知道权利受到损害以及义务人之日起计算。法律另有规定的，依照其规定。',
                '/lvxu/statute/civil-188',
                ['book' => 'general', 'article' => 188],
            ),
            new AiKnowledgeDocument(
                'civil-465',
                '《中华人民共和国民法典》第四百六十五条',
                '依法成立的合同，受法律保护。依法成立的合同，仅对当事人具有法律约束力，但是法律另有规定的除外。',
                '/lvxu/statute/civil-465',
                ['book' => 'contract', 'article' => 465],
            ),
            new AiKnowledgeDocument(
                'civil-509',
                '《中华人民共和国民法典》第五百零九条',
                '当事人应当按照约定全面履行自己的义务。当事人应当遵循诚信原则，根据合同的性质、目的和交易习惯履行通知、协助、保密等义务。',
                '/lvxu/statute/civil-509',
                ['book' => 'contract', 'article' => 509],
            ),
        ];
    }
}
