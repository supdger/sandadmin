<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;


/**
 * 知识库检索引擎扩展点。宿主内置 database 引擎；向量引擎（pgvector、Qdrant、Milvus 等）
 * 由插件实现本接口并在 AiExtensionRegistrar 登记。调用方保证传入的集合都已按组织、
 * 作用域、启停过滤且 engine 等于本实现，实现方不得再越过这批集合去读别的数据。
 */
interface AiKnowledgeProvider
{
    public function engine(): string;

    /**
     * @param list<AiKnowledgeCollection> $collections
     *
     * @return list<AiKnowledgeHit> 按相关度从高到低，条数不超过 query->limit
     */
    public function search(AiKnowledgeQuery $query, array $collections): array;

    public function upsert(AiKnowledgeCollection $collection, AiKnowledgeDocument $document): AiKnowledgeReceipt;

    public function remove(AiKnowledgeCollection $collection, string $sourceKey): bool;
}
