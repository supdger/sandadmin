<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Ai;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Ai\AiKnowledgeDocument;
use Sandadmin\Domain\Ai\AiKnowledgeQuery;
use Sandadmin\Domain\Ai\AiKnowledgeRegistry;
use Sandadmin\Domain\Ai\AiKnowledgeReplaceException;
use Sandadmin\Infra\Ai\DatabaseKnowledgeCatalog;
use Sandadmin\Infra\Ai\DatabaseKnowledgeProvider;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Module\Ai\AiKnowledgeService;
use Sandadmin\Tests\Integration\Support\AiTestSchema;
use Sandadmin\Tests\Support\Ai\SequenceIdSource;
use Sandadmin\Tests\Support\FixedClock;

/** 内置 database 检索引擎真库验证：双库同一套切片、LIKE 候选、元数据过滤与组织隔离。 */
final class DatabaseKnowledgeProviderTest extends TestCase
{
    private Connection $conn;

    private AiKnowledgeService $service;

    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            throw new \RuntimeException('integration 套件必须有 SAND_TEST_DB_URL');
        }
        $this->conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        AiTestSchema::reset($this->conn);
        $ids = new SequenceIdSource(40);
        $clock = new FixedClock();
        $engines = new AiKnowledgeRegistry();
        $engines->register(new DatabaseKnowledgeProvider($this->conn, $ids, $clock));
        $this->service = new AiKnowledgeService(new DatabaseKnowledgeCatalog($this->conn, $ids, $clock), $engines);
    }

    protected function tearDown(): void
    {
        if (isset($this->conn)) {
            AiTestSchema::reset($this->conn);
            $this->conn->close();
        }
    }

    public function testUpsertSearchFilterAndRemoveOnRealDatabase(): void
    {
        $statute = $this->service->createCollection(1, 'lvxu:statute', 'civil_code', '民法典', 'database', 7);
        $foreign = $this->service->createCollection(2, 'lvxu:statute', 'civil_code', '民法典');
        $article = new AiKnowledgeDocument(
            'civil-188',
            '《民法典》第一百八十八条',
            "向人民法院请求保护民事权利的诉讼时效期间为三年。法律另有规定的，依照其规定。\n\n"
            . '诉讼时效期间自权利人知道或者应当知道权利受到损害以及义务人之日起计算。100%_escape',
            '/lvxu/statute/civil-188',
            ['book' => 'general', 'article' => 188],
        );
        $first = $this->service->upsertDocument(1, $statute->id, $article);
        $again = $this->service->upsertDocument(1, $statute->id, $article);
        $second = $this->service->upsertDocument(1, $statute->id, new AiKnowledgeDocument('civil-1165', '《民法典》第一千一百六十五条', '行为人因过错侵害他人民事权益造成损害的，应当承担侵权责任。', '', ['book' => 'tort', 'article' => 1165]));
        $this->service->upsertDocument(2, $foreign->id, new AiKnowledgeDocument('civil-188', '另一组织', '诉讼时效期间为三年'));

        self::assertTrue($first->changed);
        self::assertGreaterThanOrEqual(1, $first->chunkCount);
        self::assertFalse($again->changed, '正文与元数据未变时不重切片');
        self::assertSame($first->documentId, $again->documentId);

        $hits = $this->service->search(new AiKnowledgeQuery(1, ['lvxu:statute'], '诉讼时效多久'));
        self::assertNotSame([], $hits);
        self::assertSame($first->documentId, $hits[0]->documentId);
        self::assertSame('/lvxu/statute/civil-188', $hits[0]->sourceUri);
        self::assertSame(188, $hits[0]->metadata['article'] ?? null);
        foreach ($hits as $hit) {
            self::assertSame($statute->id, $hit->collectionId, '另一组织的同名集合不可见');
        }

        $filtered = $this->service->search(new AiKnowledgeQuery(1, ['lvxu:statute'], '责任', 5, ['book' => 'tort']));
        self::assertCount(1, $filtered);
        self::assertSame('《民法典》第一千一百六十五条', $filtered[0]->title);

        self::assertSame([], $this->service->search(new AiKnowledgeQuery(1, ['lvxu:statute'], '%_')), '只有符号的检索词不产生候选，不会退化成全表 LIKE');

        $documents = $this->service->documents(1, $statute->id);
        self::assertCount(2, $documents);
        self::assertEqualsCanonicalizing(
            ['《民法典》第一百八十八条', '《民法典》第一千一百六十五条'],
            array_column($documents, 'title'),
        );
        self::assertGreaterThanOrEqual(1, $documents[0]['chunk_count']);
        self::assertNotSame('', $documents[0]['update_time']);
        try {
            $this->service->documents(2, $statute->id);
            self::fail('另一组织不能读取本组织文档列表');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $chunkId = $hits[0]->chunkId;
        self::assertNotNull($chunkId);
        $chunk = $this->service->readChunk(1, $chunkId);
        self::assertIsArray($chunk);
        self::assertStringContainsString('诉讼时效期间', $chunk['content']);
        self::assertSame('civil_code', $chunk['collection_name']);
        self::assertSame('lvxu:statute', $chunk['scope']);
        self::assertNull($this->service->readChunk(2, $chunkId), '另一组织不能读取切片原文');

        $guardedSame = new AiKnowledgeDocument('civil-188', '《民法典》第一百八十八条', $article->content, '/lvxu/statute/civil-188', ['book' => 'general', 'article' => 188], false);
        self::assertFalse($this->service->upsertDocument(1, $statute->id, $guardedSame)->changed, '内容完全一样时不需要替换确认');
        $guardedChanged = new AiKnowledgeDocument('civil-188', '《民法典》第一百八十八条', '诉讼时效的新修订说明。', '/lvxu/statute/civil-188', ['book' => 'general', 'article' => 188], false);
        try {
            $this->service->upsertDocument(1, $statute->id, $guardedChanged);
            self::fail('未确认替换时不能覆盖旧切片');
        } catch (AiKnowledgeReplaceException) {
            $this->addToAssertionCount(1);
        }
        $confirmedChanged = new AiKnowledgeDocument('civil-188', '《民法典》第一百八十八条', '诉讼时效的新修订说明。', '/lvxu/statute/civil-188', ['book' => 'general', 'article' => 188], true);
        $replaced = $this->service->upsertDocument(1, $statute->id, $confirmedChanged);
        self::assertTrue($replaced->changed);
        self::assertSame($first->documentId, $replaced->documentId);

        self::assertTrue($this->service->removeDocument(1, $statute->id, 'civil-188'));
        self::assertSame([], $this->service->search(new AiKnowledgeQuery(1, ['lvxu:statute'], '诉讼时效', 5, ['book' => 'general'])));
        $revived = $this->service->upsertDocument(1, $statute->id, $article);
        self::assertTrue($revived->changed, '软删后同来源键重新入库要复活并重切片');
        self::assertSame($first->documentId, $revived->documentId);

        $collections = $this->service->collections(1, 'lvxu:statute');
        self::assertCount(1, $collections);
        self::assertSame('civil_code', $collections[0]->name);
        self::assertSame(2, $collections[0]->documentCount);
        self::assertSame($first->chunkCount + $second->chunkCount, $collections[0]->chunkCount);
        self::assertSame(1, $this->service->collections(2, 'lvxu:statute')[0]->documentCount, '另一组织只看自己的文档统计');
    }

    public function testDuplicateCollectionNameIsRejected(): void
    {
        $this->service->createCollection(1, 'lvxu:case', 'cases', '案卷');

        $this->expectException(\InvalidArgumentException::class);
        $this->service->createCollection(1, 'lvxu:case', 'cases', '案卷');
    }
}
