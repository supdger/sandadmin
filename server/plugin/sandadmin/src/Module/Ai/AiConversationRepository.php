<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Doctrine\DBAL\Connection;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Task\Clock;

/** sand_ai_conversation / sand_ai_message 仓储；所有读改都同时带 org_id 与 actor_id。 */
final readonly class AiConversationRepository
{
    public function __construct(
        private Connection $connection,
        private Clock $clock,
    ) {
    }

    public function create(int $id, int $orgId, int $actorId, int $providerId, string $title, string $agentKey): void
    {
        $now = $this->now();
        $this->connection->insert('sand_ai_conversation', [
            'id' => $id,
            'org_id' => $orgId,
            'actor_id' => $actorId,
            'provider_id' => $providerId,
            'agent_key' => $agentKey,
            'title' => $title,
            'create_time' => $now,
            'update_time' => $now,
        ]);
    }

    /**
     * @template T
     *
     * @param \Closure(): T $operation
     *
     * @return T
     */
    public function runInTransaction(\Closure $operation): mixed
    {
        return $this->connection->transactional($operation);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id, int $orgId, int $actorId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, org_id, actor_id, provider_id, agent_key, title, version, last_message_time, create_time, update_time'
            . ' FROM sand_ai_conversation WHERE id = :id AND org_id = :org AND actor_id = :actor AND delete_time IS NULL',
            ['id' => $id, 'org' => $orgId, 'actor' => $actorId],
        );

        return is_array($row) ? $this->conversation($row) : null;
    }

    /** @return list<array<string, mixed>> */
    public function list(int $orgId, int $actorId, int $limit, ?int $cursor): array
    {
        $sql = 'SELECT id, org_id, actor_id, provider_id, agent_key, title, version, last_message_time, create_time, update_time'
            . ' FROM sand_ai_conversation WHERE org_id = :org AND actor_id = :actor AND delete_time IS NULL';
        $params = ['org' => $orgId, 'actor' => $actorId, 'lim' => $limit];
        if ($cursor !== null) {
            $sql .= ' AND id < :cursor';
            $params['cursor'] = $cursor;
        }
        $sql .= ' ORDER BY id DESC LIMIT :lim';
        $rows = $this->connection->fetchAllAssociative($sql, $params, ['lim' => \Doctrine\DBAL\ParameterType::INTEGER]);
        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->conversation($row);
        }

        return $items;
    }

    public function rename(int $id, int $orgId, int $actorId, string $title, int $version): void
    {
        $changed = $this->connection->executeStatement(
            'UPDATE sand_ai_conversation SET title = :title, version = version + 1, update_time = :time'
            . ' WHERE id = :id AND org_id = :org AND actor_id = :actor AND version = :version AND delete_time IS NULL',
            ['title' => $title, 'time' => $this->now(), 'id' => $id, 'org' => $orgId, 'actor' => $actorId, 'version' => $version],
        );
        if ($changed !== 1) {
            throw AiModuleException::conflict(ErrorText::detail('ai_conversation_concurrent_conflict'));
        }
    }

    public function softDelete(int $id, int $orgId, int $actorId): void
    {
        $now = $this->now();
        $changed = $this->connection->executeStatement(
            'UPDATE sand_ai_conversation SET delete_time = :delete_time, update_time = :update_time'
            . ' WHERE id = :id AND org_id = :org AND actor_id = :actor AND delete_time IS NULL',
            ['delete_time' => $now, 'update_time' => $now, 'id' => $id, 'org' => $orgId, 'actor' => $actorId],
        );
        if ($changed !== 1) {
            throw AiModuleException::notFound(ErrorText::detail('ai_conversation_not_found'));
        }
    }

    /** @param array{role:string,content:string,prompt_tokens:int,completion_tokens:int,cost_micros:int,currency:string,provider:string,model:string,request_id:string,citations:list<array<string,mixed>>} $message */
    public function append(int $id, int $conversationId, int $orgId, int $actorId, array $message): void
    {
        $now = $this->now();
        $citations = $message['citations'] === []
            ? null
            : json_encode($message['citations'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->connection->beginTransaction();
        try {
            $this->connection->executeStatement(
                'INSERT INTO sand_ai_message (id, conversation_id, org_id, actor_id, role, content, citations_json, prompt_tokens,'
                . ' completion_tokens, cost_micros, currency, provider, model, request_id, create_time) VALUES (:id, :conversation,'
                . ' :org, :actor, :role, :content, ' . SqlDialect::fromConnection($this->connection)->jsonParameter(':citations')
                . ', :prompt_tokens, :completion_tokens, :cost_micros, :currency, :provider, :model, :request_id, :create_time)',
                [
                    'id' => $id,
                    'conversation' => $conversationId,
                    'org' => $orgId,
                    'actor' => $actorId,
                    'role' => $message['role'],
                    'content' => $message['content'],
                    'citations' => $citations,
                    'prompt_tokens' => $message['prompt_tokens'],
                    'completion_tokens' => $message['completion_tokens'],
                    'cost_micros' => $message['cost_micros'],
                    'currency' => $message['currency'],
                    'provider' => $message['provider'],
                    'model' => $message['model'],
                    'request_id' => $message['request_id'],
                    'create_time' => $now,
                ],
            );
            $this->connection->update('sand_ai_conversation', [
                'last_message_time' => $now,
                'update_time' => $now,
            ], ['id' => $conversationId, 'org_id' => $orgId, 'actor_id' => $actorId]);
            $this->connection->commit();
        } catch (\Throwable $error) {
            $this->connection->rollBack();
            throw $error;
        }
    }

    /** @return list<array<string, mixed>> */
    public function messages(int $conversationId, int $orgId, int $actorId, int $limit, ?int $cursor): array
    {
        $sql = 'SELECT m.id, m.conversation_id, m.org_id, m.actor_id, m.role, m.content, m.citations_json, m.prompt_tokens,'
            . ' m.completion_tokens, m.cost_micros, m.currency, m.provider, m.model, m.request_id, m.create_time'
            . ' FROM sand_ai_message m INNER JOIN sand_ai_conversation c ON c.id = m.conversation_id'
            . ' WHERE m.conversation_id = :conversation AND m.org_id = :org AND m.actor_id = :actor AND c.actor_id = :actor AND c.delete_time IS NULL';
        $params = ['conversation' => $conversationId, 'org' => $orgId, 'actor' => $actorId, 'lim' => $limit];
        if ($cursor !== null) {
            $sql .= ' AND m.id < :cursor';
            $params['cursor'] = $cursor;
        }
        $sql .= ' ORDER BY m.id DESC LIMIT :lim';
        $rows = $this->connection->fetchAllAssociative($sql, $params, ['lim' => \Doctrine\DBAL\ParameterType::INTEGER]);
        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->message($row);
        }

        return $items;
    }

    /** @return list<array{id:string,role:string,content:string,request_id:string}> */
    public function history(int $conversationId, int $orgId, int $actorId, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT m.id, m.role, m.content, m.request_id FROM sand_ai_message m'
            . ' INNER JOIN sand_ai_conversation c ON c.id = m.conversation_id'
            . ' WHERE m.conversation_id = :conversation AND m.org_id = :org AND m.actor_id = :actor AND c.actor_id = :actor'
            . ' AND c.delete_time IS NULL ORDER BY m.id DESC LIMIT :lim',
            ['conversation' => $conversationId, 'org' => $orgId, 'actor' => $actorId, 'lim' => $limit],
            ['lim' => \Doctrine\DBAL\ParameterType::INTEGER],
        );
        $items = [];
        foreach (array_reverse($rows) as $row) {
            $id = $row['id'] ?? '';
            $role = $row['role'] ?? '';
            $content = $row['content'] ?? '';
            $requestId = $row['request_id'] ?? '';
            if (is_numeric($id) && is_string($role) && is_string($content) && is_string($requestId) && in_array($role, ['system', 'user', 'assistant'], true)) {
                $items[] = ['id' => (string) (int) $id, 'role' => $role, 'content' => $content, 'request_id' => $requestId];
            }
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function conversation(array $row): array
    {
        return [
            'id' => (string) self::int($row['id'] ?? null),
            'org_id' => (string) self::int($row['org_id'] ?? null),
            'actor_id' => (string) self::int($row['actor_id'] ?? null),
            'provider_id' => (string) self::int($row['provider_id'] ?? null),
            'agent_key' => self::str($row['agent_key'] ?? null),
            'title' => self::str($row['title'] ?? null),
            'version' => self::int($row['version'] ?? null),
            'last_message_time' => self::time($row['last_message_time'] ?? null),
            'create_time' => self::time($row['create_time'] ?? null),
            'update_time' => self::time($row['update_time'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function message(array $row): array
    {
        return [
            'id' => (string) self::int($row['id'] ?? null),
            'conversation_id' => (string) self::int($row['conversation_id'] ?? null),
            'org_id' => (string) self::int($row['org_id'] ?? null),
            'actor_id' => (string) self::int($row['actor_id'] ?? null),
            'role' => self::str($row['role'] ?? null),
            'content' => self::str($row['content'] ?? null),
            'citations' => self::citations($row['citations_json'] ?? null),
            'prompt_tokens' => self::int($row['prompt_tokens'] ?? null),
            'completion_tokens' => self::int($row['completion_tokens'] ?? null),
            'cost_micros' => self::int($row['cost_micros'] ?? null),
            'currency' => self::str($row['currency'] ?? null),
            'provider' => self::str($row['provider'] ?? null),
            'model' => self::str($row['model'] ?? null),
            'request_id' => self::str($row['request_id'] ?? null),
            'create_time' => self::time($row['create_time'] ?? null),
        ];
    }

    /** @return list<mixed> */
    private static function citations(mixed $value): array
    {
        if (!is_string($value) || $value === '') {
            return [];
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) && array_is_list($decoded) ? $decoded : [];
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }

    private static function int(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new \RuntimeException('database numeric field shape invalid');
        }

        return (int) $value;
    }

    private static function str(mixed $value): string
    {
        if (!is_string($value)) {
            throw new \RuntimeException('database string field shape invalid');
        }

        return $value;
    }

    private static function time(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DateTimeInterface::ATOM);
        }
        if (!is_string($value)) {
            throw new \RuntimeException('database time field shape invalid');
        }

        return $value;
    }
}
