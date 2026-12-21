<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support\Ai;


use Sandadmin\Domain\Ai\AiKnowledgeCollection;
use Sandadmin\Domain\Ai\AiKnowledgeDocument;
use Sandadmin\Domain\Ai\AiKnowledgeHit;
use Sandadmin\Domain\Ai\AiKnowledgeProvider;
use Sandadmin\Domain\Ai\AiKnowledgeQuery;
use Sandadmin\Domain\Ai\AiKnowledgeReceipt;
use Sandadmin\Domain\Ai\AiKnowledgeReplaceException;
use Sandadmin\Domain\Ai\AiKnowledgeText;

/**
 * 内存检索引擎：整篇文档当一个切片，按 AiKnowledgeText 打分；scoreScale 用来模拟
 * 不同引擎分值量级不同，验证服务层先归一再合并。记录每次收到的集合，便于断言隔离。
 */
final class MemoryKnowledgeProvider implements AiKnowledgeProvider
{
    /** @var array<int, array<string, array{id:int, document:AiKnowledgeDocument}>> */
    private array $documents = [];

    /** @var list<list<int>> */
    public array $searchedCollections = [];

    private int $nextId;

    public function __construct(private readonly string $engine = 'memory', private readonly float $scoreScale = 1.0, int $firstId = 1000)
    {
        $this->nextId = $firstId;
    }

    public function engine(): string
    {
        return $this->engine;
    }

    public function search(AiKnowledgeQuery $query, array $collections): array
    {
        $this->searchedCollections[] = array_map(static fn (AiKnowledgeCollection $c): int => $c->id, $collections);
        $terms = AiKnowledgeText::terms($query->text);
        $hits = [];
        foreach ($collections as $collection) {
            foreach ($this->documents[$collection->id] ?? [] as $entry) {
                $document = $entry['document'];
                $score = AiKnowledgeText::score(AiKnowledgeText::normalize($document->content), $document->title, $terms);
                if ($score <= 0.0) {
                    continue;
                }
                $hits[] = new AiKnowledgeHit(
                    $collection->id,
                    $entry['id'],
                    null,
                    $document->title,
                    $document->sourceUri,
                    AiKnowledgeText::snippet($document->content, $terms),
                    $score * $this->scoreScale,
                    $this->engine,
                    $document->metadata,
                );
            }
        }
        usort($hits, static fn (AiKnowledgeHit $a, AiKnowledgeHit $b): int => $b->score <=> $a->score);

        return array_slice($hits, 0, $query->limit);
    }

    public function upsert(AiKnowledgeCollection $collection, AiKnowledgeDocument $document): AiKnowledgeReceipt
    {
        $existing = $this->documents[$collection->id][$document->sourceKey] ?? null;
        if ($existing !== null && !$document->shouldReplace) {
            $before = $existing['document'];
            $beforeMetadata = $before->metadata;
            $afterMetadata = $document->metadata;
            ksort($beforeMetadata);
            ksort($afterMetadata);
            $changed = $before->contentHash() !== $document->contentHash()
                || $before->title !== $document->title
                || $before->sourceUri !== $document->sourceUri
                || $beforeMetadata !== $afterMetadata;
            if ($changed) {
                throw new AiKnowledgeReplaceException('knowledge document replace requires confirmation');
            }
        }
        $id = $existing['id'] ?? ++$this->nextId;
        $this->documents[$collection->id][$document->sourceKey] = ['id' => $id, 'document' => $document];

        return new AiKnowledgeReceipt($id, 1, true);
    }

    public function remove(AiKnowledgeCollection $collection, string $sourceKey): bool
    {
        if (!isset($this->documents[$collection->id][$sourceKey])) {
            return false;
        }
        unset($this->documents[$collection->id][$sourceKey]);

        return true;
    }
}
