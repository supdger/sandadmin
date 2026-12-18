<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;


/**
 * 单条检索命中；score 只在同一次检索内可比较，不同引擎的分值由服务层统一归一到 0..1。
 * citation() 产出接口与 SSE 共用的引用来源结构，编号一律字符串输出。
 */
final readonly class AiKnowledgeHit
{
    /** @var array<string, string|int|float|bool> */
    public array $metadata;

    /** @param array<string, string|int|float|bool> $metadata */
    public function __construct(
        public int $collectionId,
        public int $documentId,
        public ?int $chunkId,
        public string $title,
        public string $sourceUri,
        public string $snippet,
        public float $score,
        public string $engine,
        array $metadata = [],
    ) {
        if ($score < 0.0 || is_nan($score)) {
            throw new \InvalidArgumentException('知识库命中分值必须是非负数');
        }
        $this->metadata = $metadata;
    }

    public function withScore(float $score): self
    {
        return new self(
            $this->collectionId,
            $this->documentId,
            $this->chunkId,
            $this->title,
            $this->sourceUri,
            $this->snippet,
            $score,
            $this->engine,
            $this->metadata,
        );
    }

    /** @return array{index:int,title:string,source_uri:string,snippet:string,score:float,collection_id:string,document_id:string,chunk_id:string,engine:string} */
    public function citation(int $index): array
    {
        return [
            'index' => $index,
            'title' => $this->title,
            'source_uri' => $this->sourceUri,
            'snippet' => $this->snippet,
            'score' => round($this->score, 4),
            'collection_id' => (string) $this->collectionId,
            'document_id' => (string) $this->documentId,
            'chunk_id' => $this->chunkId === null ? '' : (string) $this->chunkId,
            'engine' => $this->engine,
        ];
    }
}
