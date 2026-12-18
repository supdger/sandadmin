<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Ai;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Ai\AiKnowledgeDocument;
use Sandadmin\Domain\Ai\AiKnowledgeQuery;
use Sandadmin\Domain\Ai\AiKnowledgeText;

final class AiKnowledgeTextTest extends TestCase
{
    public function testChineseQueryProducesBigramsAndWholeShortWord(): void
    {
        $terms = AiKnowledgeText::terms('诉讼时效 Article-188');

        self::assertContains('诉讼时效', $terms);
        self::assertContains('诉讼', $terms);
        self::assertContains('时效', $terms);
        self::assertContains('article', $terms);
        self::assertContains('188', $terms);
        self::assertLessThanOrEqual(AiKnowledgeText::MAX_TERMS, count($terms));
    }

    public function testLongParagraphIsWindowedWithOverlap(): void
    {
        $paragraph = str_repeat('甲乙丙丁戊己庚辛壬癸', 200);

        $chunks = AiKnowledgeText::chunk($paragraph, 800, 120);

        self::assertGreaterThan(2, count($chunks));
        foreach ($chunks as $chunk) {
            self::assertLessThanOrEqual(800, mb_strlen($chunk));
        }
        self::assertSame(mb_substr($chunks[0], 680, 120), mb_substr($chunks[1], 0, 120), '相邻窗口保留重叠');
    }

    public function testShortParagraphsAreMergedUntilLimit(): void
    {
        $chunks = AiKnowledgeText::chunk("第一条 甲\n\n第二条 乙\n\n\n第三条 丙", 800, 100);

        self::assertSame(["第一条 甲\n\n第二条 乙\n\n第三条 丙"], $chunks);
    }

    public function testScoreIsZeroWithoutMatchAndTitleBoosts(): void
    {
        $terms = AiKnowledgeText::terms('侵权责任');
        $body = AiKnowledgeText::normalize('行为人因过错侵害他人民事权益，应当承担侵权责任。');

        self::assertSame(0.0, AiKnowledgeText::score('合同 违约', '合同', $terms));
        self::assertGreaterThan(
            AiKnowledgeText::score($body, '总则', $terms),
            AiKnowledgeText::score($body, '侵权责任编', $terms),
        );
    }

    public function testSnippetCentersOnFirstMatch(): void
    {
        $content = str_repeat('无关内容。', 100) . '关键条款在这里' . str_repeat('结尾。', 100);

        $snippet = AiKnowledgeText::snippet($content, ['关键条款'], 60);

        self::assertStringContainsString('关键条款', $snippet);
        self::assertStringStartsWith('…', $snippet);
        self::assertStringEndsWith('…', $snippet);
    }

    public function testQueryAndDocumentRejectUnsafeInput(): void
    {
        self::assertTrue(AiKnowledgeQuery::isScope('lvxu:statute'));
        self::assertTrue(AiKnowledgeQuery::isScope('lvxu.case:civil'));
        self::assertFalse(AiKnowledgeQuery::isScope('Lvxu:statute'));
        self::assertFalse(AiKnowledgeQuery::isScope('lvxu::x'));
        self::assertFalse(AiKnowledgeQuery::isScope('../etc'));

        $this->expectException(\InvalidArgumentException::class);
        new AiKnowledgeDocument('k', '标题', '正文', 'javascript:alert(1)');
    }

    public function testMetadataFilterIsStrictEquality(): void
    {
        $query = new AiKnowledgeQuery(1, ['lvxu:case'], '合同', 5, ['year' => 2025]);

        self::assertTrue($query->matchesMetadata(['year' => 2025, 'court' => 'qd']));
        self::assertFalse($query->matchesMetadata(['year' => '2025']));
        self::assertFalse($query->matchesMetadata([]));
    }
}
