<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;


/** 知识库集合登记簿端口；所有读取都必须带组织号，作用域解析只返回启用集合。 */
interface AiKnowledgeCatalog
{
    public function create(int $orgId, string $scope, string $name, string $title, string $engine, ?int $actorId): AiKnowledgeCollection;

    public function find(int $orgId, int $id): ?AiKnowledgeCollection;

    public function findByName(int $orgId, string $scope, string $name): ?AiKnowledgeCollection;

    /**
     * @param list<string> $scopes
     * @param list<int>|null $ids
     *
     * @return list<AiKnowledgeCollection>
     */
    public function enabledIn(int $orgId, array $scopes, ?array $ids = null): array;

    /** @return list<AiKnowledgeCollection> */
    public function listAll(int $orgId, ?string $scope = null): array;
}
