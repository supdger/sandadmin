<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Ai;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Sandadmin\Domain\Ai\AiIdSource;
use Sandadmin\Domain\Ai\AiKnowledgeCollection;
use Sandadmin\Domain\Ai\AiKnowledgeDocument;
use Sandadmin\Domain\Ai\AiKnowledgeHit;
use Sandadmin\Domain\Ai\AiKnowledgeProvider;
use Sandadmin\Domain\Ai\AiKnowledgeQuery;
use Sandadmin\Domain\Ai\AiKnowledgeReceipt;
use Sandadmin\Domain\Ai\AiKnowledgeReplaceException;
use Sandadmin\Domain\Ai\AiKnowledgeText;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Task\Clock;

/**
 * 内置 database 检索引擎：切片落 sand_ai_knowledge_chunk，检索用归一化文本 LIKE 做候选、
 * 应用层打分排序。候选上限 CANDIDATE_LIMIT 防止大集合全量回表；规模上来后应换成向量或
 * 全文引擎扩展，而不是放宽这里的上限。
 */
final class DatabaseKnowledgeProvider implements AiKnowledgeProvider
{
    public const ENGINE = 'database';
    private const CANDIDATE_LIMIT = 400;
    private const MAX_CHUNKS = 4000;
    private const MAX_HITS_PER_DOCUMENT = 2;

    private ?SqlDialect $dialect = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly AiIdSource $ids,
        private readonly Clock $clock,
    ) {
    }

    public function engine(): string
    {
        return self::ENGINE;
    }

    public function search(AiKnowledgeQuery $query, array $collections): array
    {
        $ids = [];
        foreach ($collections as $collection) {
            if ($collection->orgId === $query->orgId && $collection->engine === self::ENGINE && $collection->isEnabled()) {
                $ids[] = $collection->id;
            }
        }
        $terms = AiKnowledgeText::terms($query->text);
        if ($ids === [] || $terms === []) {
            return [];
        }
        $dialect = $this->dialect();
        $likes = [];
        $params = ['org' => $query->orgId, 'ids' => $ids, 'lim' => self::CANDIDATE_LIMIT];
        $types = ['ids' => ArrayParameterType::INTEGER, 'lim' => ParameterType::INTEGER];
        foreach ($terms as $index => $term) {
            $likes[] = "c.search_text LIKE :t{$index} ESCAPE '!'";
            $params['t' . $index] = '%' . $dialect->escapeLike($term) . '%';
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT c.id, c.collection_id, c.document_id, c.content, c.search_text, d.title, d.source_uri, d.metadata_json'
            . ' FROM sand_ai_knowledge_chunk c INNER JOIN sand_ai_knowledge_document d ON d.id = c.document_id'
            . ' WHERE c.org_id = :org AND d.org_id = :org AND c.collection_id IN (:ids) AND d.delete_time IS NULL'
            . ' AND (' . implode(' OR ', $likes) . ') ORDER BY c.id DESC LIMIT :lim',
            $params,
            $types,
        );
        $scored = [];
        foreach ($rows as $row) {
            $searchText = self::text($row['search_text'] ?? null);
            $title = self::text($row['title'] ?? null);
            $metadata = self::metadata($row['metadata_json'] ?? null);
            if (!$query->matchesMetadata($metadata)) {
                continue;
            }
            $score = AiKnowledgeText::score($searchText, $title, $terms);
            if ($score <= 0.0) {
                continue;
            }
            $scored[] = new AiKnowledgeHit(
                self::int($row['collection_id'] ?? null),
                self::int($row['document_id'] ?? null),
                self::int($row['id'] ?? null),
                $title,
                self::text($row['source_uri'] ?? null),
                AiKnowledgeText::snippet(self::text($row['content'] ?? null), $terms),
                $score,
                self::ENGINE,
                $metadata,
            );
        }
        usort($scored, static fn (AiKnowledgeHit $a, AiKnowledgeHit $b): int => $b->score <=> $a->score ?: $b->chunkId <=> $a->chunkId);
        $perDocument = [];
        $hits = [];
        foreach ($scored as $hit) {
            $perDocument[$hit->documentId] = ($perDocument[$hit->documentId] ?? 0) + 1;
            if ($perDocument[$hit->documentId] > self::MAX_HITS_PER_DOCUMENT) {
                continue;
            }
            $hits[] = $hit;
            if (count($hits) >= $query->limit) {
                break;
            }
        }

        return $hits;
    }

    public function upsert(AiKnowledgeCollection $collection, AiKnowledgeDocument $document): AiKnowledgeReceipt
    {
        $chunks = AiKnowledgeText::chunk($document->content);
        if (count($chunks) > self::MAX_CHUNKS) {
            throw new \InvalidArgumentException('知识库文档切片过多，请拆分后再入库');
        }
        $metadataJson = json_encode($document->metadata === [] ? new \stdClass() : $document->metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $hash = $document->contentHash();
        $sortedMetadata = $document->metadata;
        ksort($sortedMetadata);
        $dialect = $this->dialect();
        $now = $dialect->formatTime($this->clock->now());

        return $this->connection->transactional(function (Connection $connection) use ($collection, $document, $chunks, $metadataJson, $hash, $sortedMetadata, $dialect, $now): AiKnowledgeReceipt {
            $existing = $connection->fetchAssociative(
                'SELECT id, title, source_uri, metadata_json, content_hash, chunk_count, delete_time FROM sand_ai_knowledge_document'
                . ' WHERE collection_id = :collection AND org_id = :org AND source_key = :source_key',
                ['collection' => $collection->id, 'org' => $collection->orgId, 'source_key' => $document->sourceKey],
            );
            if (is_array($existing)
                && ($existing['delete_time'] ?? null) === null
                && self::text($existing['content_hash'] ?? null) === $hash
                && self::text($existing['title'] ?? null) === $document->title
                && self::text($existing['source_uri'] ?? null) === $document->sourceUri
                && self::metadata($existing['metadata_json'] ?? null) === $sortedMetadata) {
                return new AiKnowledgeReceipt(self::int($existing['id'] ?? null), self::int($existing['chunk_count'] ?? null), false);
            }
            if (is_array($existing)) {
                if (!$document->shouldReplace) {
                    throw new AiKnowledgeReplaceException('knowledge document replace requires confirmation');
                }
                $documentId = self::int($existing['id'] ?? null);
                $connection->executeStatement(
                    'UPDATE sand_ai_knowledge_document SET title = :title, source_uri = :source_uri,'
                    . ' metadata_json = ' . $dialect->jsonParameter(':metadata') . ', content_hash = :hash, chunk_count = :chunks,'
                    . ' version = version + 1, update_time = :now, delete_time = NULL WHERE id = :id AND org_id = :org',
                    [
                        'title' => $document->title,
                        'source_uri' => $document->sourceUri,
                        'metadata' => $metadataJson,
                        'hash' => $hash,
                        'chunks' => count($chunks),
                        'now' => $now,
                        'id' => $documentId,
                        'org' => $collection->orgId,
                    ],
                );
                $connection->executeStatement(
                    'DELETE FROM sand_ai_knowledge_chunk WHERE document_id = :id AND org_id = :org',
                    ['id' => $documentId, 'org' => $collection->orgId],
                );
            } else {
                $documentId = $this->ids->next();
                $connection->executeStatement(
                    'INSERT INTO sand_ai_knowledge_document (id, org_id, collection_id, source_key, title, source_uri, metadata_json,'
                    . ' content_hash, chunk_count, create_time, update_time) VALUES (:id, :org, :collection, :source_key, :title,'
                    . ' :source_uri, ' . $dialect->jsonParameter(':metadata') . ', :hash, :chunks, :now, :now)',
                    [
                        'id' => $documentId,
                        'org' => $collection->orgId,
                        'collection' => $collection->id,
                        'source_key' => $document->sourceKey,
                        'title' => $document->title,
                        'source_uri' => $document->sourceUri,
                        'metadata' => $metadataJson,
                        'hash' => $hash,
                        'chunks' => count($chunks),
                        'now' => $now,
                    ],
                );
            }
            foreach ($chunks as $seq => $chunk) {
                $connection->insert('sand_ai_knowledge_chunk', [
                    'id' => $this->ids->next(),
                    'org_id' => $collection->orgId,
                    'collection_id' => $collection->id,
                    'document_id' => $documentId,
                    'seq' => $seq,
                    'content' => $chunk,
                    'search_text' => AiKnowledgeText::normalize($document->title . ' ' . $chunk),
                    'token_count' => AiKnowledgeText::tokenCount($chunk),
                    'create_time' => $now,
                ]);
            }

            return new AiKnowledgeReceipt($documentId, count($chunks), true);
        });
    }

    public function remove(AiKnowledgeCollection $collection, string $sourceKey): bool
    {
        $now = $this->dialect()->formatTime($this->clock->now());

        return $this->connection->transactional(function (Connection $connection) use ($collection, $sourceKey, $now): bool {
            $id = $connection->fetchOne(
                'SELECT id FROM sand_ai_knowledge_document WHERE collection_id = :collection AND org_id = :org'
                . ' AND source_key = :source_key AND delete_time IS NULL',
                ['collection' => $collection->id, 'org' => $collection->orgId, 'source_key' => $sourceKey],
            );
            if (!is_numeric($id)) {
                return false;
            }
            $connection->executeStatement(
                'DELETE FROM sand_ai_knowledge_chunk WHERE document_id = :id AND org_id = :org',
                ['id' => (int) $id, 'org' => $collection->orgId],
            );
            $connection->executeStatement(
                'UPDATE sand_ai_knowledge_document SET chunk_count = 0, delete_time = :now, update_time = :now'
                . ' WHERE id = :id AND org_id = :org',
                ['now' => $now, 'id' => (int) $id, 'org' => $collection->orgId],
            );

            return true;
        });
    }

    /** @return array<string, string|int|float|bool> */
    private static function metadata(mixed $raw): array
    {
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        $clean = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key) && (is_string($value) || is_int($value) || is_float($value) || is_bool($value))) {
                $clean[$key] = $value;
            }
        }
        ksort($clean);

        return $clean;
    }

    private static function int(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new \RuntimeException('知识库数值字段形状非法');
        }

        return (int) $value;
    }

    private static function text(mixed $value): string
    {
        if (!is_string($value)) {
            throw new \RuntimeException('知识库文本字段形状非法');
        }

        return $value;
    }

    private function dialect(): SqlDialect
    {
        return $this->dialect ??= SqlDialect::fromConnection($this->connection);
    }
}
