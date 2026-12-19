<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Ai\AiAgentSpec;
use Sandadmin\Domain\Ai\AiIdSource;
use Sandadmin\Domain\Idempotency\IdempotencyConflict;
use Sandadmin\Domain\Idempotency\IdempotencyStore;

/** 会话服务：会话列表、重命名、删除、消息游标分页与用量落库。 */
final readonly class AiConversationService
{
    public function __construct(
        private AiConversationRepository $conversations,
        private AiProviderService $providers,
        private AiIdSource $ids,
        private ?IdempotencyStore $idempotency = null,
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

    /**
     * 同一幂等键的用户提问只落一次；重试仍会继续生成，但不重复插入 user 消息。
     * 流式回答无法同步重放，response 只存占用标记与各次生成的 request_id，不存消息正文。
     *
     * @param array{role:string,content:string,prompt_tokens?:int,completion_tokens?:int,cost_micros?:int,currency?:string,provider?:string,model?:string,request_id:string,citations?:list<array<string,mixed>>} $message
     *
     * @return array{reused:bool,request_id:?string,generation_ids:list<string>} generation_ids 是本次重试前这一逻辑提问已经用过的请求号
     */
    public function appendUserOnce(int $orgId, int $actorId, int $conversationId, array $message, ?string $idempotencyKey, string $requestHash): array
    {
        if ($idempotencyKey !== null && preg_match('/^[A-Za-z0-9._~-]{1,128}$/', $idempotencyKey) !== 1) {
            throw AiModuleException::invalid(['idempotency_key' => [ErrorText::detail('idempotency_key_invalid')]]);
        }
        if (preg_match('/^[0-9a-f]{64}$/', $requestHash) !== 1) {
            throw new \InvalidArgumentException('stream idempotency request hash invalid');
        }
        if ($message['request_id'] === '') {
            throw new \InvalidArgumentException('stream user prompt request id missing');
        }
        $store = $this->idempotency;
        if (!$store instanceof IdempotencyStore || $actorId <= 0 || $idempotencyKey === null) {
            $this->append($orgId, $actorId, $conversationId, $message);
            return ['reused' => false, 'request_id' => null, 'generation_ids' => []];
        }
        $found = $store->findActive($actorId, $idempotencyKey);
        if ($found !== null) {
            if ($found['request_hash'] === $requestHash) {
                return self::reuseStoredGeneration($store, $actorId, $idempotencyKey, $requestHash, $found['response'], $message['request_id']);
            }
            throw self::idempotencyReuse();
        }
        try {
            $this->conversations->runInTransaction(function () use ($orgId, $actorId, $conversationId, $message, $store, $idempotencyKey, $requestHash): void {
                $this->append($orgId, $actorId, $conversationId, $message);
                $store->record($actorId, $idempotencyKey, $requestHash, [
                    'stored' => true,
                    'request_id' => $message['request_id'],
                    'generation_ids' => [$message['request_id']],
                ]);
            });
        } catch (IdempotencyConflict) {
            $found = $store->findActive($actorId, $idempotencyKey);
            if ($found !== null && $found['request_hash'] === $requestHash) {
                return self::reuseStoredGeneration($store, $actorId, $idempotencyKey, $requestHash, $found['response'], $message['request_id']);
            }
            throw self::idempotencyReuse();
        }

        return ['reused' => false, 'request_id' => null, 'generation_ids' => []];
    }

    /**
     * @return array{reused:true,request_id:string,generation_ids:list<string>}
     */
    private static function reuseStoredGeneration(IdempotencyStore $store, int $actorId, string $idempotencyKey, string $requestHash, mixed $response, string $currentRequestId): array
    {
        $generationIds = self::readGenerationIds($response);
        $firstRequestId = $generationIds[0] ?? null;
        if ($firstRequestId === null) {
            throw new \RuntimeException('stream idempotency generation missing');
        }
        $nextIds = in_array($currentRequestId, $generationIds, true) ? $generationIds : [...$generationIds, $currentRequestId];
        $store->replaceResponse($actorId, $idempotencyKey, $requestHash, [
            'stored' => true,
            'request_id' => $firstRequestId,
            'generation_ids' => $nextIds,
        ]);

        return ['reused' => true, 'request_id' => $firstRequestId, 'generation_ids' => $generationIds];
    }

    /** @return list<string> */
    private static function readGenerationIds(mixed $response): array
    {
        $value = null;
        $requestId = null;
        if (is_array($response)) {
            $value = $response['generation_ids'] ?? null;
            $requestId = $response['request_id'] ?? null;
        }
        if ($response instanceof \stdClass) {
            $value = $response->generation_ids ?? null;
            $requestId = $response->request_id ?? null;
        }
        $ids = [];
        if (is_array($value)) {
            foreach ($value as $item) {
                if (is_string($item) && $item !== '' && !in_array($item, $ids, true)) {
                    $ids[] = $item;
                }
            }
        }
        if ($ids === [] && is_string($requestId) && $requestId !== '') {
            $ids[] = $requestId;
        }

        return $ids;
    }

    private static function idempotencyReuse(): AiModuleException
    {
        return new AiModuleException(
            ErrorText::forCode(ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED),
            ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED,
            409,
        );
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

    /** @return list<array{role:string,content:string,request_id:string}> */
    public function history(int $orgId, int $actorId, int $conversationId): array
    {
        $this->require($orgId, $actorId, $conversationId);

        return $this->conversations->history($conversationId, $orgId, $actorId, 20);
    }
}
