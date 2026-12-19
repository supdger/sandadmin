<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\tests\Unit;

use PHPUnit\Framework\TestCase;
use plugin\lvxu\app\knowledge\StatuteExampleService;
use Sandadmin\Domain\Ai\AiKnowledgeRegistry;
use Sandadmin\Module\Ai\AiKnowledgeService;
use Sandadmin\Tests\Support\Ai\MemoryKnowledgeCatalog;
use Sandadmin\Tests\Support\Ai\MemoryKnowledgeProvider;

final class StatuteExampleServiceTest extends TestCase
{
    public function testSeedsCivilCodeAndReturnsNumberedCitationByOrg(): void
    {
        $catalog = new MemoryKnowledgeCatalog();
        $engines = new AiKnowledgeRegistry();
        $engines->register(new MemoryKnowledgeProvider('database'));
        $service = new AiKnowledgeService($catalog, $engines);
        $examples = new StatuteExampleService($service);

        $seeded = $examples->seed(1);
        self::assertSame(3, $seeded['documents']);
        self::assertGreaterThan(0, $seeded['collection_id']);

        $citations = $examples->searchCitations(1, '诉讼时效', 3);
        self::assertNotEmpty($citations);
        $index = $citations[0]['index'] ?? null;
        self::assertIsInt($index);
        self::assertSame(1, $index);
        self::assertSame('[1]', '[' . $index . ']');
        self::assertSame('《中华人民共和国民法典》第一百八十八条', $citations[0]['title'] ?? null);
        self::assertSame('/lvxu/statute/civil-188', $citations[0]['source_uri'] ?? null);
        self::assertSame((string) $seeded['collection_id'], $citations[0]['collection_id'] ?? null);

        self::assertSame([], $examples->searchCitations(2, '诉讼时效', 3), '其他组织不能读到本组织知识库');
    }
}
