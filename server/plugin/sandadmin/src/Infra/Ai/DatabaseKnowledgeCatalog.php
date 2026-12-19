<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Ai;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Sandadmin\Domain\Ai\AiIdSource;
use Sandadmin\Domain\Ai\AiKnowledgeCatalog;
use Sandadmin\Domain\Ai\AiKnowledgeCollection;
use Sandadmin\Domain\Ai\AiKnowledgeQuery;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Task\Clock;

/** sand_ai_knowledge_collection 登记簿；每条查询都带 org_id，软删集合对检索不可见。 */
final class DatabaseKnowledgeCatalog implements AiKnowledgeCatalog
{
    private const COLUMNS = 'id, org_id, scope, name, title, engine, status';

    private ?SqlDialect $dialect = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly AiIdSource $ids,
        private readonly Clock $clock,
    ) {
    }

    public function create(int $orgId, string $scope, string $name, string $title, string $engine, ?int $actorId): AiKnowledgeCollection
    {
        if (trim($title) === '' || mb_strlen($title) > 120) {
            throw new \InvalidArgumentException('知识库集合标题不能为空且不能超过 120 字符');
        }
        $collection = new AiKnowledgeCollection($this->ids->next(), $orgId, $scope, $name, $title, $engine);
        $now = $this->dialect()->formatTime($this->clock->now());
        try {
            $this->connection->insert('sand_ai_knowledge_collection', [
                'id' => $collection->id,
                'org_id' => $orgId,
                'scope' => $scope,
                'name' => $name,
                'title' => $title,
                'engine' => $engine,
                'created_by' => $actorId,
                'create_time' => $now,
                'update_time' => $now,
            ]);
        } catch (UniqueConstraintViolationException $error) {
            throw new \InvalidArgumentException('同一作用域下知识库集合名已存在', 0, $error);
        }

        return $collection;
    }

    public function find(int $orgId, int $id): ?AiKnowledgeCollection
    {
        $row = $this->connection->fetchAssociative(
            'SELECT ' . self::COLUMNS . ' FROM sand_ai_knowledge_collection'
            . ' WHERE id = :id AND org_id = :org AND delete_time IS NULL',
            ['id' => $id, 'org' => $orgId],
        );

        return is_array($row) ? self::collection($row) : null;
    }

    public function findByName(int $orgId, string $scope, string $name): ?AiKnowledgeCollection
    {
        $row = $this->connection->fetchAssociative(
            'SELECT ' . self::COLUMNS . ' FROM sand_ai_knowledge_collection'
            . ' WHERE org_id = :org AND scope = :scope AND name = :name AND delete_time IS NULL',
            ['org' => $orgId, 'scope' => $scope, 'name' => $name],
        );

        return is_array($row) ? self::collection($row) : null;
    }

    public function enabledIn(int $orgId, array $scopes, ?array $ids = null): array
    {
        foreach ($scopes as $scope) {
            if (!AiKnowledgeQuery::isScope($scope)) {
                throw new \InvalidArgumentException('知识库作用域非法');
            }
        }
        if ($scopes === [] || $ids === []) {
            return [];
        }
        $sql = 'SELECT ' . self::COLUMNS . ' FROM sand_ai_knowledge_collection'
            . ' WHERE org_id = :org AND scope IN (:scopes) AND status = 1 AND delete_time IS NULL';
        $params = ['org' => $orgId, 'scopes' => $scopes];
        $types = ['scopes' => ArrayParameterType::STRING];
        if ($ids !== null) {
            $sql .= ' AND id IN (:ids)';
            $params['ids'] = $ids;
            $types['ids'] = ArrayParameterType::INTEGER;
        }
        $rows = $this->connection->fetchAllAssociative($sql . ' ORDER BY id', $params, $types);

        return array_map(self::collection(...), $rows);
    }

    public function listAll(int $orgId, ?string $scope = null): array
    {
        $sql = 'SELECT c.' . str_replace(', ', ', c.', self::COLUMNS)
            . ', COALESCE(d.document_count, 0) AS document_count, COALESCE(d.chunk_count, 0) AS chunk_count'
            . ' FROM sand_ai_knowledge_collection c'
            . ' LEFT JOIN ('
            . 'SELECT collection_id, COUNT(*) AS document_count, COALESCE(SUM(chunk_count), 0) AS chunk_count'
            . ' FROM sand_ai_knowledge_document WHERE org_id = :document_org AND delete_time IS NULL GROUP BY collection_id'
            . ') d ON d.collection_id = c.id'
            . ' WHERE c.org_id = :org AND c.delete_time IS NULL';
        $params = ['org' => $orgId, 'document_org' => $orgId];
        if ($scope !== null) {
            if (!AiKnowledgeQuery::isScope($scope)) {
                throw new \InvalidArgumentException('知识库作用域非法');
            }
            $sql .= ' AND c.scope = :scope';
            $params['scope'] = $scope;
        }
        $rows = $this->connection->fetchAllAssociative($sql . ' ORDER BY c.id LIMIT 500', $params);

        return array_map(self::collection(...), $rows);
    }

    /** @param array<string, mixed> $row */
    private static function collection(array $row): AiKnowledgeCollection
    {
        $id = $row['id'] ?? null;
        $org = $row['org_id'] ?? null;
        $status = $row['status'] ?? null;
        $scope = $row['scope'] ?? null;
        $name = $row['name'] ?? null;
        $title = $row['title'] ?? null;
        $engine = $row['engine'] ?? null;
        $documentCount = $row['document_count'] ?? 0;
        $chunkCount = $row['chunk_count'] ?? 0;
        if (!is_numeric($id) || !is_numeric($org) || !is_numeric($status)
            || !is_numeric($documentCount) || !is_numeric($chunkCount)
            || !is_string($scope) || !is_string($name) || !is_string($title) || !is_string($engine)) {
            throw new \RuntimeException('知识库集合行形状非法');
        }

        return new AiKnowledgeCollection(
            (int) $id,
            (int) $org,
            $scope,
            $name,
            $title,
            $engine,
            (int) $status,
            (int) $documentCount,
            (int) $chunkCount,
        );
    }

    private function dialect(): SqlDialect
    {
        return $this->dialect ??= SqlDialect::fromConnection($this->connection);
    }
}
