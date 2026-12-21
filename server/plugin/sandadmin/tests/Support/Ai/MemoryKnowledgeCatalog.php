<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support\Ai;

use Sandadmin\Domain\Ai\AiKnowledgeCatalog;
use Sandadmin\Domain\Ai\AiKnowledgeCollection;

/** 内存知识库集合登记簿；与数据库实现同口径：按组织隔离、作用域解析只返回启用集合。 */
final class MemoryKnowledgeCatalog implements AiKnowledgeCatalog
{
    /** @var array<int, AiKnowledgeCollection> */
    private array $collections = [];

    private int $nextId;

    public function __construct(int $firstId = 100)
    {
        $this->nextId = $firstId;
    }

    public function create(int $orgId, string $scope, string $name, string $title, string $engine, ?int $actorId): AiKnowledgeCollection
    {
        if ($this->findByName($orgId, $scope, $name) !== null) {
            throw new \InvalidArgumentException('duplicate collection');
        }
        $collection = new AiKnowledgeCollection(++$this->nextId, $orgId, $scope, $name, $title, $engine);
        $this->collections[$collection->id] = $collection;

        return $collection;
    }

    public function disable(int $id): void
    {
        $old = $this->collections[$id];
        $this->collections[$id] = new AiKnowledgeCollection($old->id, $old->orgId, $old->scope, $old->name, $old->title, $old->engine, 2);
    }

    public function find(int $orgId, int $id): ?AiKnowledgeCollection
    {
        $collection = $this->collections[$id] ?? null;

        return $collection !== null && $collection->orgId === $orgId ? $collection : null;
    }

    public function findByName(int $orgId, string $scope, string $name): ?AiKnowledgeCollection
    {
        foreach ($this->collections as $collection) {
            if ($collection->orgId === $orgId && $collection->scope === $scope && $collection->name === $name) {
                return $collection;
            }
        }

        return null;
    }

    public function enabledIn(int $orgId, array $scopes, ?array $ids = null): array
    {
        $found = [];
        foreach ($this->collections as $collection) {
            if ($collection->orgId === $orgId && $collection->isEnabled() && in_array($collection->scope, $scopes, true)
                && ($ids === null || in_array($collection->id, $ids, true))) {
                $found[] = $collection;
            }
        }

        return $found;
    }

    public function listAll(int $orgId, ?string $scope = null): array
    {
        $found = [];
        foreach ($this->collections as $collection) {
            if ($collection->orgId === $orgId && ($scope === null || $collection->scope === $scope)) {
                $found[] = $collection;
            }
        }

        return $found;
    }

    public function listDocuments(int $orgId, int $collectionId): array
    {
        return [];
    }

    public function readChunk(int $orgId, int $chunkId): ?array
    {
        return null;
    }
}
