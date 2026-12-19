<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;


/** 知识库集合快照；engine 决定由哪个检索实现负责，status 1 启用 / 2 停用。 */
final readonly class AiKnowledgeCollection
{
    public function __construct(
        public int $id,
        public int $orgId,
        public string $scope,
        public string $name,
        public string $title,
        public string $engine,
        public int $status = 1,
        public int $documentCount = 0,
        public int $chunkCount = 0,
    ) {
        if ($id < 1 || $orgId < 1) {
            throw new \InvalidArgumentException('知识库集合编号与组织号必须是正整数');
        }
        if (!AiKnowledgeQuery::isScope($scope)) {
            throw new \InvalidArgumentException('知识库作用域非法');
        }
        if (preg_match('/^[a-z][a-z0-9_]{0,63}$/', $name) !== 1) {
            throw new \InvalidArgumentException('知识库集合名必须是小写蛇形');
        }
        if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', $engine) !== 1) {
            throw new \InvalidArgumentException('知识库检索引擎标识非法');
        }
        if ($documentCount < 0 || $chunkCount < 0) {
            throw new \InvalidArgumentException('知识库统计不能为负数');
        }
    }

    public function isEnabled(): bool
    {
        return $this->status === 1;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => (string) $this->id,
            'scope' => $this->scope,
            'name' => $this->name,
            'title' => $this->title,
            'engine' => $this->engine,
            'status' => $this->status,
            'document_count' => $this->documentCount,
            'chunk_count' => $this->chunkCount,
        ];
    }
}
