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
    public function append(int $orgId, int $actorId, int $conversationId, array $message): int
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
        $id = $this->ids->next();
        $this->conversations->append($id, $conversationId, $orgId, $actorId, [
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

        return $id;
    }

    /**
     * 生成回答和它的生成序号同事务落库；并发抢号时整条回滚后顺延，不留下无正文的派生记录。
     *
     * @param array{role:string,content:string,prompt_tokens?:int,completion_tokens?:int,cost_micros?:int,currency?:string,provider?:string,model?:string,request_id?:string,citations?:list<array<string,mixed>>} $message
     * @param array{key:string,request_hash:string,generation_key:string} $generation
     */
    public function appendWithTrace(int $orgId, int $actorId, int $conversationId, array $message, array $generation): int
    {
        $store = $this->idempotency;
        if (!$store instanceof IdempotencyStore || $actorId <= 0) {
            return $this->append($orgId, $actorId, $conversationId, $message);
        }
        while (true) {
            $attempts = self::readGenerationAttempts($store, $actorId, $generation['key'], $generation['request_hash'], $generation['generation_key']);
            $attemptKey = self::buildAttemptKey($generation['key'], $generation['generation_key'], $attempts['next_attempt']);
            try {
                return $this->conversations->runInTransaction(function () use ($orgId, $actorId, $conversationId, $message, $store, $generation, $attemptKey): int {
                    $messageId = $this->append($orgId, $actorId, $conversationId, $message);
                    $store->record($actorId, $attemptKey, $generation['request_hash'], [
                        'answer_message_id' => (string) $messageId,
                        'request_id' => $message['request_id'] ?? '',
                    ]);

                    return $messageId;
                });
            } catch (IdempotencyConflict) {
                continue;
            }
        }
    }

    /**
     * 同一幂等键的用户提问只落一次；重试仍会继续生成，但不重复插入 user 消息。
     * 每次生成回答后另占一条不可变派生幂等记录，记精确消息编号，不依赖调用方可复用的请求号。
     *
     * @param array{role:string,content:string,prompt_tokens?:int,completion_tokens?:int,cost_micros?:int,currency?:string,provider?:string,model?:string,request_id:string,citations?:list<array<string,mixed>>} $message
     *
     * @return array{reused:bool,message_ids:list<string>,generation:?array{key:string,request_hash:string,generation_key:string}} message_ids 是重试前这一逻辑提问已经落库的消息编号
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
            return ['reused' => false, 'message_ids' => [], 'generation' => null];
        }
        $generationKey = bin2hex(random_bytes(16));
        $found = $store->findActive($actorId, $idempotencyKey);
        if ($found !== null) {
            if ($found['request_hash'] === $requestHash) {
                return self::reuseStoredGeneration($store, $actorId, $idempotencyKey, $requestHash, $found['response']);
            }
            throw self::idempotencyReuse();
        }
        try {
            $this->conversations->runInTransaction(function () use ($orgId, $actorId, $conversationId, $message, $store, $idempotencyKey, $requestHash, $generationKey): void {
                $messageId = $this->append($orgId, $actorId, $conversationId, $message);
                $store->record($actorId, $idempotencyKey, $requestHash, [
                    'stored' => true,
                    'request_id' => $message['request_id'],
                    'generation_key' => $generationKey,
                    'prompt_message_id' => (string) $messageId,
                ]);
            });
        } catch (IdempotencyConflict) {
            $found = $store->findActive($actorId, $idempotencyKey);
            if ($found !== null && $found['request_hash'] === $requestHash) {
                return self::reuseStoredGeneration($store, $actorId, $idempotencyKey, $requestHash, $found['response']);
            }
            throw self::idempotencyReuse();
        }

        return [
            'reused' => false,
            'message_ids' => [],
            'generation' => ['key' => $idempotencyKey, 'request_hash' => $requestHash, 'generation_key' => $generationKey],
        ];
    }

    /**
     * @return array{reused:true,message_ids:list<string>,generation:array{key:string,request_hash:string,generation_key:string}}
     */
    private static function reuseStoredGeneration(IdempotencyStore $store, int $actorId, string $idempotencyKey, string $requestHash, mixed $response): array
    {
        $firstMessageId = self::readStoredField($response, 'prompt_message_id');
        $generationKey = self::readStoredField($response, 'generation_key');
        if ($firstMessageId === null || $generationKey === null) {
            throw new \RuntimeException('stream idempotency generation missing');
        }
        $attempts = self::readGenerationAttempts($store, $actorId, $idempotencyKey, $requestHash, $generationKey);

        return [
            'reused' => true,
            'message_ids' => [$firstMessageId, ...$attempts['message_ids']],
            'generation' => ['key' => $idempotencyKey, 'request_hash' => $requestHash, 'generation_key' => $generationKey],
        ];
    }

    /** @return array{message_ids:list<string>,next_attempt:int} */
    private static function readGenerationAttempts(IdempotencyStore $store, int $actorId, string $idempotencyKey, string $requestHash, string $generationKey): array
    {
        $messageIds = [];
        $attempt = 1;
        while (true) {
            $found = $store->findActive($actorId, self::buildAttemptKey($idempotencyKey, $generationKey, $attempt));
            if ($found === null) {
                return ['message_ids' => $messageIds, 'next_attempt' => $attempt];
            }
            if ($found['request_hash'] !== $requestHash) {
                throw new \RuntimeException('stream idempotency generation corrupted');
            }
            $messageId = self::readStoredField($found['response'], 'answer_message_id');
            if ($messageId === null) {
                throw new \RuntimeException('stream idempotency generation missing');
            }
            if (!in_array($messageId, $messageIds, true)) {
                $messageIds[] = $messageId;
            }
            $attempt++;
        }
    }

    private static function buildAttemptKey(string $idempotencyKey, string $generationKey, int $attempt): string
    {
        // 外部键字符集不含 #，派生键不会和用户原文相撞。
        return '#ai-stream-' . hash('sha256', 'ai.stream.retry|' . $idempotencyKey . '|' . $generationKey . '|' . $attempt);
    }

    private static function readStoredField(mixed $response, string $name): ?string
    {
        $value = null;
        if (is_array($response)) {
            $value = $response[$name] ?? null;
        }
        if ($response instanceof \stdClass) {
            $fields = get_object_vars($response);
            $value = $fields[$name] ?? null;
        }

        return is_string($value) && $value !== '' ? $value : null;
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

    /** @return list<array{id:string,role:string,content:string,request_id:string}> */
    public function history(int $orgId, int $actorId, int $conversationId): array
    {
        $this->require($orgId, $actorId, $conversationId);

        return $this->conversations->history($conversationId, $orgId, $actorId, 20);
    }
}
