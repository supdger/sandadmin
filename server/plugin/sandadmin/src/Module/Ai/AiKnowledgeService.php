<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Sandadmin\Domain\Ai\AiKnowledgeCatalog;
use Sandadmin\Domain\Ai\AiKnowledgeCollection;
use Sandadmin\Domain\Ai\AiKnowledgeDocument;
use Sandadmin\Domain\Ai\AiKnowledgeHit;
use Sandadmin\Domain\Ai\AiKnowledgeProvider;
use Sandadmin\Domain\Ai\AiKnowledgeQuery;
use Sandadmin\Domain\Ai\AiKnowledgeReceipt;
use Sandadmin\Domain\Ai\AiKnowledgeRegistry;

/**
 * 知识库统一门面：业务插件入库、检索与对话工具都走这里。集合先按组织 + 作用域 + 启停
 * 解析，再按 engine 分派给检索实现；各引擎分值先在自身内归一到 0..1 再合并排序，
 * 未登记引擎的集合直接跳过而不是报错，保证一个向量插件下线不拖垮整个检索。
 */
final readonly class AiKnowledgeService
{
    public function __construct(
        private AiKnowledgeCatalog $catalog,
        private AiKnowledgeRegistry $engines,
    ) {
    }

    public function createCollection(
        int $orgId,
        string $scope,
        string $name,
        string $title,
        string $engine = 'database',
        ?int $actorId = null,
    ): AiKnowledgeCollection {
        if (!$this->engines->has($engine)) {
            throw new \InvalidArgumentException('knowledge engine not registered: ' . $engine);
        }

        return $this->catalog->create($orgId, $scope, $name, $title, $engine, $actorId);
    }

    /** 按 组织 + 作用域 + 集合名 取集合，不存在时创建；业务插件初始化知识库时用。 */
    public function ensureCollection(int $orgId, string $scope, string $name, string $title, string $engine = 'database'): AiKnowledgeCollection
    {
        return $this->catalog->findByName($orgId, $scope, $name)
            ?? $this->createCollection($orgId, $scope, $name, $title, $engine);
    }

    public function upsertDocument(int $orgId, int $collectionId, AiKnowledgeDocument $document): AiKnowledgeReceipt
    {
        $collection = $this->requireCollection($orgId, $collectionId);

        return $this->provider($collection)->upsert($collection, $document);
    }

    public function removeDocument(int $orgId, int $collectionId, string $sourceKey): bool
    {
        $collection = $this->requireCollection($orgId, $collectionId);

        return $this->provider($collection)->remove($collection, $sourceKey);
    }

    /** @return list<AiKnowledgeHit> */
    public function search(AiKnowledgeQuery $query): array
    {
        $collections = $this->catalog->enabledIn($query->orgId, $query->scopes, $query->collectionIds);
        $byEngine = [];
        foreach ($collections as $collection) {
            if ($collection->orgId === $query->orgId && in_array($collection->scope, $query->scopes, true)) {
                $byEngine[$collection->engine][] = $collection;
            }
        }
        $merged = [];
        foreach ($byEngine as $engine => $group) {
            $provider = $this->engines->get($engine);
            if ($provider === null) {
                continue;
            }
            $allowed = [];
            foreach ($group as $collection) {
                $allowed[$collection->id] = true;
            }
            $hits = [];
            $max = 0.0;
            foreach ($provider->search($query, $group) as $hit) {
                if (!isset($allowed[$hit->collectionId]) || !$query->matchesMetadata($hit->metadata)) {
                    continue;
                }
                $hits[] = $hit;
                $max = max($max, $hit->score);
            }
            foreach ($hits as $hit) {
                $merged[] = $max > 0.0 ? $hit->withScore($hit->score / $max) : $hit;
            }
        }
        usort($merged, static fn (AiKnowledgeHit $a, AiKnowledgeHit $b): int => $b->score <=> $a->score);

        return array_slice($merged, 0, $query->limit);
    }

    /** @return list<AiKnowledgeCollection> */
    public function collections(int $orgId, ?string $scope = null): array
    {
        return $this->catalog->listAll($orgId, $scope);
    }

    public function collection(int $orgId, int $collectionId): ?AiKnowledgeCollection
    {
        return $this->catalog->find($orgId, $collectionId);
    }

    /**
     * @return list<array{id:string,source_key:string,title:string,source_uri:string,chunk_count:int,version:int,create_time:string,update_time:string}>
     */
    public function documents(int $orgId, int $collectionId): array
    {
        $this->requireCollection($orgId, $collectionId);

        return $this->catalog->listDocuments($orgId, $collectionId);
    }

    /**
     * @return array{id:string,document_id:string,collection_id:string,seq:int,content:string,token_count:int,create_time:string,document_title:string,source_uri:string,collection_name:string,collection_title:string,scope:string}|null
     */
    public function readChunk(int $orgId, int $chunkId): ?array
    {
        return $this->catalog->readChunk($orgId, $chunkId);
    }

    /**
     * 把命中转成带序号的引用来源，序号从 1 起，对话回答里用 [n] 指向它。
     *
     * @param list<AiKnowledgeHit> $hits
     *
     * @return list<array<string, mixed>>
     */
    public static function citations(array $hits): array
    {
        $items = [];
        foreach ($hits as $index => $hit) {
            $items[] = $hit->citation($index + 1);
        }

        return $items;
    }

    private function requireCollection(int $orgId, int $collectionId): AiKnowledgeCollection
    {
        $collection = $this->catalog->find($orgId, $collectionId);
        if (!$collection instanceof AiKnowledgeCollection) {
            throw new \InvalidArgumentException('knowledge collection not found in org');
        }

        return $collection;
    }

    private function provider(AiKnowledgeCollection $collection): AiKnowledgeProvider
    {
        $provider = $this->engines->get($collection->engine);
        if ($provider === null) {
            throw new \InvalidArgumentException('knowledge engine not registered: ' . $collection->engine);
        }

        return $provider;
    }
}
