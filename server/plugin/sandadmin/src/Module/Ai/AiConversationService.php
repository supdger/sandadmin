<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\Ai\AiAgentSpec;
use Sandadmin\Domain\Ai\AiIdSource;

/** 会话服务：会话列表、重命名、删除、消息游标分页与用量落库。 */
final readonly class AiConversationService
{
    public function __construct(
        private AiConversationRepository $conversations,
        private AiProviderService $providers,
        private AiIdSource $ids,
    ) {
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    public function create(int $orgId, int $actorId, array $body, string $agentKey = AiAgentSpec::DEFAULT_KEY): array
    {
        $providerId = AiInput::snowflake($body, 'provider_id');
        $provider = $this->providers->require($providerId, $orgId);
        if ($provider->status !== 1) {
            throw AiModuleException::invalid(['provider_id' => [ErrorText::detail('ai_provider_disabled')]]);
        }
        $title = AiInput::text($body, 'title', 120, false) ?? ErrorText::detail('ai_conversation_default_title');
        $id = $this->ids->next();
        $this->conversations->create($id, $orgId, $actorId, $providerId, $title, $agentKey);
        $created = $this->conversations->find($id, $orgId, $actorId);
        if (!is_array($created)) {
            throw new \RuntimeException('conversation missing after insert');
        }

        return $created;
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{items: list<array<string, mixed>>, next_cursor: ?string}
     */
    public function list(int $orgId, int $actorId, array $query): array
    {
        $limit = AiInput::limit($query);
        $items = $this->conversations->list($orgId, $actorId, $limit + 1, AiInput::cursor($query));
        $next = null;
        if (count($items) > $limit) {
            array_pop($items);
            $last = $items[array_key_last($items)] ?? null;
            $next = is_array($last) && is_string($last['id'] ?? null) ? $last['id'] : null;
        }

        return ['items' => $items, 'next_cursor' => $next];
    }

    /** @param array<string, mixed> $body */
    public function rename(int $orgId, int $actorId, int $id, array $body): void
    {
        $title = AiInput::text($body, 'title', 120);
        if ($title === null) {
            throw AiModuleException::invalid(['title' => [ErrorText::detail('ai_conversation_title_required')]]);
        }
        $conversation = $this->conversations->find($id, $orgId, $actorId);
        if (!is_array($conversation)) {
            throw AiModuleException::notFound(ErrorText::detail('ai_conversation_not_found'));
        }
        $version = AiInput::version($body);
        if ($version !== $conversation['version']) {
            throw AiModuleException::conflict(ErrorText::detail('ai_conversation_concurrent_conflict'));
        }
        $this->conversations->rename($id, $orgId, $actorId, $title, $version);
    }

    public function delete(int $orgId, int $actorId, int $id): void
    {
        $this->conversations->softDelete($id, $orgId, $actorId);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{items: list<array<string, mixed>>, next_cursor: ?string}
     */
    public function messages(int $orgId, int $actorId, int $id, array $query): array
    {
        if (!is_array($this->conversations->find($id, $orgId, $actorId))) {
            throw AiModuleException::notFound(ErrorText::detail('ai_conversation_not_found'));
        }
        $limit = AiInput::limit($query);
        $items = $this->conversations->messages($id, $orgId, $actorId, $limit + 1, AiInput::cursor($query));
        $next = null;
        if (count($items) > $limit) {
            array_pop($items);
            $last = $items[array_key_last($items)] ?? null;
            $next = is_array($last) && is_string($last['id'] ?? null) ? $last['id'] : null;
        }

        return ['items' => $items, 'next_cursor' => $next];
    }

    /** @param array{role:string,content:string,prompt_tokens?:int,completion_tokens?:int,cost_micros?:int,currency?:string,provider?:string,model?:string,request_id?:string,citations?:list<array<string,mixed>>} $message */
    public function append(int $orgId, int $actorId, int $conversationId, array $message): void
    {
        if (!is_array($this->conversations->find($conversationId, $orgId, $actorId))) {
            throw AiModuleException::notFound(ErrorText::detail('ai_conversation_not_found'));
        }
        if (!in_array($message['role'], ['system', 'user', 'assistant', 'tool'], true)) {
            throw AiModuleException::invalid(['role' => [ErrorText::detail('ai_message_role_invalid')]]);
        }
        if (mb_strlen($message['content']) > 20000) {
            throw AiModuleException::invalid(['content' => [ErrorText::detail('ai_message_too_long')]]);
        }
        $this->conversations->append($this->ids->next(), $conversationId, $orgId, $actorId, [
            'role' => $message['role'],
            'content' => $message['content'],
            'prompt_tokens' => $message['prompt_tokens'] ?? 0,
            'completion_tokens' => $message['completion_tokens'] ?? 0,
            'cost_micros' => $message['cost_micros'] ?? 0,
            'currency' => $message['currency'] ?? 'USD',
            'provider' => $message['provider'] ?? '',
            'model' => $message['model'] ?? '',
            'request_id' => $message['request_id'] ?? '',
            'citations' => $message['citations'] ?? [],
        ]);
    }

    /** @return array<string, mixed> */
    public function require(int $orgId, int $actorId, int $conversationId): array
    {
        $conversation = $this->conversations->find($conversationId, $orgId, $actorId);
        if (!is_array($conversation)) {
            throw AiModuleException::notFound(ErrorText::detail('ai_conversation_not_found'));
        }

        return $conversation;
    }

    /** @return list<array{role:string,content:string}> */
    public function history(int $orgId, int $actorId, int $conversationId): array
    {
        $this->require($orgId, $actorId, $conversationId);

        return $this->conversations->history($conversationId, $orgId, $actorId, 20);
    }
}
