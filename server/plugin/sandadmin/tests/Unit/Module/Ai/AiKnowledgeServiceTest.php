<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Ai;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Ai\AiKnowledgeDocument;
use Sandadmin\Domain\Ai\AiKnowledgeQuery;
use Sandadmin\Domain\Ai\AiKnowledgeRegistry;
use Sandadmin\Domain\Ai\AiRedactor;
use Sandadmin\Domain\Ai\AiToolContext;
use Sandadmin\Domain\Ai\AiToolPolicy;
use Sandadmin\Domain\Ai\AiToolRegistry;
use Sandadmin\Domain\Ai\AiToolSandbox;
use Sandadmin\Domain\Ai\AiToolSpec;
use Sandadmin\Domain\Ai\AiToolTier;
use Sandadmin\Module\Ai\AiKnowledgeService;
use Sandadmin\Module\Ai\Tool\KnowledgeSearchTool;
use Sandadmin\Tests\Support\Ai\FakePermissionProbe;
use Sandadmin\Tests\Support\Ai\MemoryKnowledgeCatalog;
use Sandadmin\Tests\Support\Ai\MemoryKnowledgeProvider;
use Sandadmin\Tests\Support\Ai\MemoryToolAudit;

final class AiKnowledgeServiceTest extends TestCase
{
    private MemoryKnowledgeCatalog $catalog;

    private MemoryKnowledgeProvider $database;

    private MemoryKnowledgeProvider $vector;

    private AiKnowledgeService $service;

    protected function setUp(): void
    {
        $this->catalog = new MemoryKnowledgeCatalog();
        $this->database = new MemoryKnowledgeProvider('database');
        $this->vector = new MemoryKnowledgeProvider('lvxu_vector', 1000.0);
        $engines = new AiKnowledgeRegistry();
        $engines->register($this->database);
        $engines->register($this->vector);
        $this->service = new AiKnowledgeService($this->catalog, $engines);
    }

    public function testSearchOnlyTouchesCollectionsOfOrgAndScope(): void
    {
        $statute = $this->service->createCollection(1, 'lvxu:statute', 'civil_code', '民法典');
        $otherScope = $this->service->createCollection(1, 'lvxu:internal', 'memo', '内部备忘');
        $otherOrg = $this->service->createCollection(2, 'lvxu:statute', 'civil_code', '民法典');
        $this->service->upsertDocument(1, $statute->id, $this->doc('art-1165', '第一千一百六十五条', '行为人因过错侵害他人民事权益造成损害的，应当承担侵权责任。'));
        $this->service->upsertDocument(1, $otherScope->id, $this->doc('memo-1', '侵权备忘', '侵权责任内部讨论记录'));
        $this->service->upsertDocument(2, $otherOrg->id, $this->doc('art-1165', '第一千一百六十五条', '侵权责任 另一组织'));

        $hits = $this->service->search(new AiKnowledgeQuery(1, ['lvxu:statute'], '侵权责任'));

        self::assertCount(1, $hits);
        self::assertSame($statute->id, $hits[0]->collectionId);
        self::assertSame([[$statute->id]], $this->database->searchedCollections, '检索引擎只能收到本组织本作用域的集合');
    }

    public function testDisabledCollectionAndUnknownEngineAreSkipped(): void
    {
        $active = $this->service->createCollection(1, 'lvxu:statute', 'active', '有效');
        $disabled = $this->service->createCollection(1, 'lvxu:statute', 'disabled', '停用');
        $orphan = $this->catalog->create(1, 'lvxu:statute', 'orphan', '引擎已下线', 'gone_engine', null);
        $this->service->upsertDocument(1, $active->id, $this->doc('a', '合同', '合同违约责任'));
        $this->service->upsertDocument(1, $disabled->id, $this->doc('b', '合同', '合同违约责任'));
        $this->catalog->disable($disabled->id);

        $hits = $this->service->search(new AiKnowledgeQuery(1, ['lvxu:statute'], '违约'));

        self::assertCount(1, $hits);
        self::assertSame($active->id, $hits[0]->collectionId);
        self::assertNotSame($orphan->id, $hits[0]->collectionId);
    }

    public function testScoresAreNormalizedPerEngineBeforeMerging(): void
    {
        $db = $this->service->createCollection(1, 'lvxu:statute', 'db', '数据库引擎');
        $vec = $this->service->createCollection(1, 'lvxu:statute', 'vec', '向量引擎', 'lvxu_vector');
        $this->service->upsertDocument(1, $db->id, $this->doc('db-1', '诉讼时效', '向人民法院请求保护民事权利的诉讼时效期间为三年。诉讼时效'));
        $this->service->upsertDocument(1, $vec->id, $this->doc('vec-1', '时效', '诉讼时效中止'));

        $hits = $this->service->search(new AiKnowledgeQuery(1, ['lvxu:statute'], '诉讼时效', 5));

        self::assertCount(2, $hits);
        foreach ($hits as $hit) {
            self::assertLessThanOrEqual(1.0, $hit->score, '引擎原始分值量级不同，合并前必须归一');
            self::assertEqualsWithDelta(1.0, $hit->score, 0.0001, '每个引擎内最高分归一为 1');
        }
    }

    public function testMetadataFilterAndCitationNumbering(): void
    {
        $collection = $this->service->createCollection(1, 'lvxu:case', 'cases', '案卷');
        $this->service->upsertDocument(1, $collection->id, $this->doc('c-1', '买卖合同纠纷', '买卖合同 违约金 调整', ['court' => 'qingdao', 'year' => 2025]));
        $this->service->upsertDocument(1, $collection->id, $this->doc('c-2', '买卖合同纠纷二', '买卖合同 解除', ['court' => 'jinan', 'year' => 2025]));

        $hits = $this->service->search(new AiKnowledgeQuery(1, ['lvxu:case'], '买卖合同', 5, ['court' => 'qingdao']));
        $citations = AiKnowledgeService::citations($hits);

        self::assertCount(1, $citations);
        self::assertSame(1, $citations[0]['index']);
        self::assertSame('买卖合同纠纷', $citations[0]['title']);
        self::assertSame((string) $collection->id, $citations[0]['collection_id']);
    }

    public function testCreateCollectionRejectsUnregisteredEngine(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service->createCollection(1, 'lvxu:statute', 'x', 'x', 'milvus');
    }

    public function testUpsertRejectsCollectionOfAnotherOrg(): void
    {
        $collection = $this->service->createCollection(2, 'lvxu:statute', 'civil_code', '民法典');

        $this->expectException(\InvalidArgumentException::class);
        $this->service->upsertDocument(1, $collection->id, $this->doc('a', 'a', 'a'));
    }

    public function testRemoveDocumentThenSearchMisses(): void
    {
        $collection = $this->service->ensureCollection(1, 'lvxu:statute', 'civil_code', '民法典');
        self::assertSame($collection->id, $this->service->ensureCollection(1, 'lvxu:statute', 'civil_code', '民法典')->id);
        $this->service->upsertDocument(1, $collection->id, $this->doc('art-1', '物权', '不动产登记'));

        self::assertTrue($this->service->removeDocument(1, $collection->id, 'art-1'));
        self::assertFalse($this->service->removeDocument(1, $collection->id, 'art-1'));
        self::assertSame([], $this->service->search(new AiKnowledgeQuery(1, ['lvxu:statute'], '不动产')));
    }

    public function testKnowledgeToolOnlySearchesScopesGrantedByAgent(): void
    {
        $statute = $this->service->createCollection(1, 'lvxu:statute', 'civil_code', '民法典');
        $internal = $this->service->createCollection(1, 'lvxu:internal', 'memo', '内部');
        $this->service->upsertDocument(1, $statute->id, $this->doc('a', '侵权', '侵权责任'));
        $this->service->upsertDocument(1, $internal->id, $this->doc('b', '侵权内部', '侵权责任内部'));
        [$sandbox] = $this->sandbox();
        $policy = new AiToolPolicy([KnowledgeSearchTool::NAME], AiToolTier::Read);

        $granted = $sandbox->invoke(new AiToolContext(1, 7, 'req-k', 'lvxu.case_assistant', ['lvxu:statute']), KnowledgeSearchTool::NAME, ['query' => '侵权'], null, $policy);
        $escalated = $sandbox->invoke(new AiToolContext(1, 7, 'req-k', 'lvxu.case_assistant', ['lvxu:statute']), KnowledgeSearchTool::NAME, ['query' => '侵权', 'scope' => 'lvxu:internal'], null, $policy);
        $noScope = $sandbox->invoke(new AiToolContext(1, 7, 'req-k', 'sandadmin.assistant'), KnowledgeSearchTool::NAME, ['query' => '侵权'], null, $policy);

        self::assertTrue($granted->succeeded());
        $hits = $granted->output['hits'] ?? null;
        self::assertIsArray($hits);
        self::assertCount(1, $hits);
        self::assertSame('AI_TOOL_EXECUTION', $escalated->errorCode, '模型自报作用域不能越过 Agent 授权');
        self::assertSame('AI_TOOL_EXECUTION', $noScope->errorCode, '没有作用域的 Agent 不能退化成全组织检索');
    }

    /** @return array{AiToolSandbox} */
    private function sandbox(): array
    {
        $probe = new FakePermissionProbe();
        $probe->addMember(1, 7);
        $probe->grant(1, 7, 'ai:knowledge:search');
        $registry = new AiToolRegistry();
        $registry->register(new AiToolSpec(
            KnowledgeSearchTool::NAME,
            '知识库检索',
            AiToolTier::Read,
            'ai:knowledge:search',
            KnowledgeSearchTool::inputSchema(),
            KnowledgeSearchTool::outputSchema(),
            new KnowledgeSearchTool($this->service),
        ));

        return [new AiToolSandbox($registry, $probe, new AiRedactor(), null, new MemoryToolAudit())];
    }

    /** @param array<string, string|int|float|bool> $metadata */
    private function doc(string $key, string $title, string $content, array $metadata = []): AiKnowledgeDocument
    {
        return new AiKnowledgeDocument($key, $title, $content, '/lvxu/statute/' . $key, $metadata);
    }
}
