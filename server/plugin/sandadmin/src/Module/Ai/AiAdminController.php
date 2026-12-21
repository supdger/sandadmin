<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\Stream\StreamRuntime;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Ai\AiAgentSpec;
use Sandadmin\Domain\Ai\AiDigest;
use Sandadmin\Domain\Ai\AiKnowledgeCollection;
use Sandadmin\Domain\Ai\AiKnowledgeDocument;
use Sandadmin\Domain\Ai\AiKnowledgeQuery;
use Sandadmin\Domain\Ai\AiKnowledgeReplaceException;
use Sandadmin\Domain\Ai\AiToolEvent;
use Sandadmin\Domain\Ai\AiToolOutcome;
use Sandadmin\Domain\Ai\AiToolTier;
use Sandadmin\Domain\Stream\StreamCloseReason;
use Sandadmin\Domain\Stream\StreamLimitException;
use Sandadmin\Domain\Tenancy\SingleOrgContext;
use Sandadmin\Http\ApiOutcome;
use Sandadmin\Http\BizKernel;
use Sandadmin\Http\PrincipalProvider;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Http\SessionPrincipalProvider;
use Sandadmin\Infra\Stream\SseStreamWriter;
use Sandadmin\Module\Ai\Tool\KnowledgeSearchTool;
use Sandadmin\Module\Org\OrgException;
use support\Request;
use support\Response;
use Workerman\Connection\TcpConnection;

/** SandAI 后台入口：身份统一走内核 PrincipalProvider，权限逐次查真实库。 */
final class AiAdminController
{
    private const ORG_ID = SingleOrgContext::DEFAULT_ORG_ID;
    private const KNOWLEDGE_ID_KEYS = [
        'id' => true,
        'collection_id' => true,
        'document_id' => true,
        'chunk_id' => true,
    ];

    public function __construct(
        private readonly ?AiModuleFactory $factory = null,
        private readonly ?RequestContextStore $contexts = null,
        private readonly ?PrincipalProvider $principal = null,
    ) {
    }

    public function providersIndex(Request $request): Response
    {
        return $this->run($request, 'ai:provider:index', 'providers.index');
    }

    public function providerOptionsIndex(Request $request): Response
    {
        return $this->run($request, 'ai:conversation:index', 'provider-options.index');
    }

    public function providersStore(Request $request): Response
    {
        return $this->run($request, 'ai:provider:create', 'providers.store');
    }

    public function providersUpdate(Request $request, string $provider_id): Response
    {
        return $this->run($request, 'ai:provider:update', 'providers.update', $provider_id);
    }

    public function providersDestroy(Request $request, string $provider_id): Response
    {
        return $this->run($request, 'ai:provider:delete', 'providers.destroy', $provider_id);
    }

    public function providersTest(Request $request, string $provider_id): Response
    {
        return $this->run($request, 'ai:provider:test', 'providers.test', $provider_id);
    }

    public function agentsIndex(Request $request): Response
    {
        return $this->run($request, 'ai:conversation:index', 'agents.index');
    }

    public function knowledgeCollectionsIndex(Request $request): Response
    {
        return $this->run($request, 'ai:knowledge:index', 'knowledge.collections');
    }

    public function knowledgeSearch(Request $request): Response
    {
        return $this->run($request, 'ai:knowledge:search', 'knowledge.search');
    }

    public function knowledgeDocumentsIndex(Request $request, string $collection_id): Response
    {
        return $this->run($request, 'ai:knowledge:index', 'knowledge.documents.index', $collection_id);
    }

    public function knowledgeDocumentsStore(Request $request, string $collection_id): Response
    {
        return $this->run($request, 'ai:knowledge-document:create', 'knowledge.documents.store', $collection_id);
    }

    public function knowledgeChunksShow(Request $request, string $chunk_id): Response
    {
        return $this->run($request, 'ai:knowledge:search', 'knowledge.chunks.show', $chunk_id);
    }

    public function conversationsIndex(Request $request): Response
    {
        return $this->run($request, 'ai:conversation:index', 'conversations.index');
    }

    public function conversationsStore(Request $request): Response
    {
        return $this->run($request, 'ai:conversation:create', 'conversations.store');
    }

    public function conversationsUpdate(Request $request, string $conversation_id): Response
    {
        return $this->run($request, 'ai:conversation:update', 'conversations.update', $conversation_id);
    }

    public function conversationsDestroy(Request $request, string $conversation_id): Response
    {
        return $this->run($request, 'ai:conversation:delete', 'conversations.destroy', $conversation_id);
    }

    public function conversationsMessages(Request $request, string $conversation_id): Response
    {
        return $this->run($request, 'ai:conversation:index', 'conversations.messages', $conversation_id);
    }

    public function conversationsStream(Request $request): Response
    {
        $contexts = $this->contexts ?? new RequestContextStore();
        $context = $contexts->ensure($request);
        try {
            [$factory, $principal] = $this->runtime($contexts);
            $actor = $principal->resolve($request);
            if ($actor === null) {
                return $this->send(ApiOutcome::fail(401, ErrorCodeRegistry::UNAUTHENTICATED, ErrorText::forCode('UNAUTHENTICATED'), [], $context->requestId));
            }
            $actorId = $actor->userId;
            $resolvedContext = $contexts->ensure($request);
            $authzVersion = $resolvedContext->user !== null ? $resolvedContext->user->authzVersion : 1;
            $this->permit($factory, $actorId, 'ai:conversation:chat');
            $body = $this->body($request);
            $conversationId = AiInput::snowflake($body, 'conversation_id');
            $message = AiInput::text($body, 'message', 8000);
            $conversation = $factory->conversations->require(self::ORG_ID, $actorId, $conversationId);
            $rawProviderId = $conversation['provider_id'] ?? null;
            if (!is_string($rawProviderId)) {
                throw new \RuntimeException('conversation provider id shape invalid');
            }
            $providerId = AiInput::pathId($rawProviderId, 'provider_id');
            $provider = $factory->providers->require($providerId, self::ORG_ID);
            if ($provider->status !== 1) {
                throw AiModuleException::invalid(['conversation_id' => [ErrorText::detail('ai_provider_disabled')]]);
            }
            if ($message === null) {
                throw AiModuleException::invalid(['message' => [ErrorText::detail('ai_message_required')]]);
            }
            $agentKey = $conversation['agent_key'] ?? null;
            $plan = $factory->chatPlan(is_string($agentKey) ? $agentKey : '', $provider, self::ORG_ID, $actorId);
            $secret = $factory->providers->secret($provider);
            $history = $factory->conversations->history(self::ORG_ID, $actorId, $conversationId);
            $connection = $request->connection;
            if (!$connection instanceof TcpConnection) {
                return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::detail('ai_stream_connection_unsupported'), [], $context->requestId));
            }
            $supervisor = StreamRuntime::supervisor('ai_stream');
            if ($supervisor->activeCount() >= $supervisor->profile()->streamLimit()) {
                throw new StreamLimitException();
            }
            $rawIdempotencyKey = $request->header('idempotency-key');
            $idempotencyKey = is_string($rawIdempotencyKey) && trim($rawIdempotencyKey) !== '' ? trim($rawIdempotencyKey) : null;
            $promptWrite = $factory->conversations->appendUserOnce(self::ORG_ID, $actorId, $conversationId, [
                'role' => 'user',
                'content' => $message,
                'request_id' => $context->requestId,
            ], $idempotencyKey, self::hashStreamRequest($conversationId, $body));
            if ($promptWrite['reused']) {
                $history = self::dropRetriedGeneration($history, $promptWrite['message_ids']);
            }
            $writer = new SseStreamWriter($connection, $supervisor->profile()->backpressure());
            $session = $supervisor->open((string) $actorId, $authzVersion, $writer, $factory->streamProbe());
            $session->start();
            try {
                $factory->streams()->start(
                    $session,
                    $provider,
                    $secret,
                    $history,
                    $message,
                    $conversationId,
                    self::ORG_ID,
                    $actorId,
                    $context->requestId,
                    $plan,
                    userPromptStored: true,
                    generation: $promptWrite['generation'],
                );
            } catch (\Throwable $error) {
                $session->close(StreamCloseReason::Failed);
                throw $error;
            }

            return new Response(200, [
                'Content-Type' => 'text/event-stream',
                'Cache-Control' => 'no-cache',
                'X-Accel-Buffering' => 'no',
            ]);
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $context->requestId));
        } catch (StreamLimitException $error) {
            return $this->send(ApiOutcome::fail(429, $error->errorCode(), $error->getMessage(), [], $context->requestId));
        } catch (AiModuleException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $context->requestId));
        } catch (\Throwable $error) {
            error_log('AiAdminController 流式异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode('INTERNAL_ERROR'), [], $context->requestId));
        }
    }

    private function run(Request $request, string $permission, string $action, string $pathId = ''): Response
    {
        $contexts = $this->contexts ?? new RequestContextStore();
        $context = $contexts->ensure($request);
        try {
            [$factory, $principal] = $this->runtime($contexts);
            $actor = $principal->resolve($request);
            if ($actor === null) {
                throw new AiModuleException(ErrorText::forCode('UNAUTHENTICATED'), ErrorCodeRegistry::UNAUTHENTICATED, 401);
            }
            $actorId = $actor->userId;
            $this->permit($factory, $actorId, $permission);
            $requestId = $context->requestId;
            $outcome = match ($action) {
                'providers.index' => ApiOutcome::ok($factory->providers->list(self::ORG_ID), $requestId),
                'provider-options.index' => ApiOutcome::ok(['items' => $factory->providers->listEnabledOptions(self::ORG_ID)], $requestId),
                'providers.store' => ApiOutcome::ok($factory->providers->create(self::ORG_ID, $actorId, $this->body($request)), $requestId),
                'providers.update' => ApiOutcome::ok(
                    $factory->providers->update(self::ORG_ID, $actorId, AiInput::pathId($pathId, 'provider_id'), $this->body($request)),
                    $requestId,
                ),
                'providers.destroy' => $this->deleteProvider($factory, $actorId, $pathId, $requestId),
                'providers.test' => ApiOutcome::ok($factory->providers->test(self::ORG_ID, AiInput::pathId($pathId, 'provider_id')), $requestId),
                'conversations.index' => ApiOutcome::ok($factory->conversations->list(self::ORG_ID, $actorId, $this->query($request)), $requestId),
                'conversations.store' => ApiOutcome::ok($this->createConversation($factory, $actorId, $this->body($request)), $requestId),
                'agents.index' => ApiOutcome::ok(['items' => array_map(self::agentRow(...), $factory->usableAgents(self::ORG_ID, $actorId))], $requestId),
                'knowledge.collections' => ApiOutcome::ok($this->collections($factory, $actorId, $requestId, $this->query($request)), $requestId),
                'knowledge.search' => ApiOutcome::ok($this->searchKnowledge($factory, $actorId, $requestId, $this->body($request)), $requestId),
                'knowledge.documents.index' => ApiOutcome::ok($this->documents($factory, $actorId, $requestId, $pathId), $requestId),
                'knowledge.documents.store' => ApiOutcome::ok($this->ingestDocument($factory, $actorId, $requestId, $pathId, $this->body($request)), $requestId),
                'knowledge.chunks.show' => ApiOutcome::ok($this->chunkDetail($factory, $actorId, $requestId, $pathId), $requestId),
                'conversations.update' => $this->renameConversation($factory, $actorId, $pathId, $this->body($request), $requestId),
                'conversations.destroy' => $this->deleteConversation($factory, $actorId, $pathId, $requestId),
                'conversations.messages' => ApiOutcome::ok(
                    $factory->conversations->messages(self::ORG_ID, $actorId, AiInput::pathId($pathId, 'conversation_id'), $this->query($request)),
                    $requestId,
                ),
                default => throw new \RuntimeException('unknown ai admin action'),
            };

            return $this->send($outcome);
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $context->requestId));
        } catch (AiModuleException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $context->requestId));
        } catch (\Throwable $error) {
            error_log('AiAdminController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode('INTERNAL_ERROR'), [], $context->requestId));
        }
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function createConversation(AiModuleFactory $factory, int $actorId, array $body): array
    {
        $agentKey = AiInput::text($body, 'agent_key', 96, false) ?? AiAgentSpec::DEFAULT_KEY;
        $agent = $factory->agents->get($agentKey);
        if (!$agent instanceof AiAgentSpec) {
            throw AiModuleException::invalid(['agent_key' => [ErrorText::detail('ai_agent_not_found')]]);
        }
        if (!$factory->permissions->hasPermission(self::ORG_ID, $actorId, $agent->permission)) {
            throw AiModuleException::denied();
        }

        return $factory->conversations->create(self::ORG_ID, $actorId, $body, $agent->key);
    }

    /** @return array<string, mixed> */
    private static function agentRow(AiAgentSpec $agent): array
    {
        return [
            'key' => $agent->key,
            'owner' => $agent->owner,
            'title' => $agent->title,
            'description' => $agent->description,
            'tools' => $agent->tools,
            'max_tier' => $agent->maxTier->value,
            'model' => $agent->model,
            'knowledge_scopes' => $agent->knowledgeScopes,
        ];
    }

    /**
     * 后台知识库集合列举：只返回当前操作人可用 Agent 获准作用域交集内的集合，
     * 返回前统一经 AiRedactor 脱敏，并写入成功与拒绝审计事件。
     *
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private function collections(AiModuleFactory $factory, int $actorId, string $requestId, array $query): array
    {
        $started = microtime(true);
        $scope = AiInput::text($query, 'scope', 64, false);
        if ($scope !== null && !AiKnowledgeQuery::isScope($scope)) {
            throw AiModuleException::invalid(['scope' => [ErrorText::detail('ai_knowledge_scope_invalid')]]);
        }
        $redactedInput = $factory->redactor->redactArray(['scope' => $scope]);
        $inputDigest = AiDigest::ofArguments($redactedInput);
        $grantedScopes = $this->grantedKnowledgeScopes($factory, $actorId);
        if ($grantedScopes === [] || ($scope !== null && !in_array($scope, $grantedScopes, true))) {
            $factory->toolAudit->record(new AiToolEvent(
                self::ORG_ID,
                $actorId,
                $requestId,
                'knowledge_collections',
                AiToolTier::Read,
                AiToolOutcome::REJECTED,
                ErrorCodeRegistry::PERMISSION_DENIED,
                $inputDigest,
                hash('sha256', '{}'),
                (int) round((microtime(true) - $started) * 1000),
            ));
            throw AiModuleException::denied();
        }
        $items = [];
        foreach ($factory->knowledge->collections(self::ORG_ID, $scope) as $collection) {
            if (in_array($collection->scope, $grantedScopes, true)) {
                $items[] = $collection->toArray();
            }
        }
        $payload = $this->redactKnowledgePayload($factory, ['items' => $items]);
        $factory->toolAudit->record(new AiToolEvent(
            self::ORG_ID,
            $actorId,
            $requestId,
            'knowledge_collections',
            AiToolTier::Read,
            AiToolOutcome::SUCCEEDED,
            null,
            $inputDigest,
            AiDigest::ofArguments($payload),
            (int) round((microtime(true) - $started) * 1000),
        ));

        return $payload;
    }

    /**
     * 后台检索入口：只允许在当前操作人可用 Agent 获准的 knowledgeScopes 交集内检索，
     * 结果统一经 AiRedactor 脱敏并落工具审计账本。
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function searchKnowledge(AiModuleFactory $factory, int $actorId, string $requestId, array $body): array
    {
        $started = microtime(true);
        $scope = AiInput::text($body, 'scope', 64);
        if ($scope === null || !AiKnowledgeQuery::isScope($scope)) {
            throw AiModuleException::invalid(['scope' => [ErrorText::detail('ai_knowledge_scope_invalid')]]);
        }
        $text = AiInput::text($body, 'query', AiKnowledgeQuery::MAX_TEXT_CHARS);
        if ($text === null) {
            throw AiModuleException::invalid(['query' => [ErrorText::detail('ai_knowledge_query_required')]]);
        }
        $limit = $body['limit'] ?? 5;
        if (is_string($limit) && ctype_digit($limit)) {
            $limit = (int) $limit;
        }
        if (!is_int($limit) || $limit < 1 || $limit > AiKnowledgeQuery::MAX_LIMIT) {
            throw AiModuleException::invalid(['limit' => [ErrorText::detail('ai_knowledge_limit_invalid')]]);
        }
        $filters = [];
        $rawFilters = $body['filters'] ?? [];
        if (!is_array($rawFilters)) {
            throw AiModuleException::invalid(['filters' => [ErrorText::detail('ai_knowledge_filters_invalid')]]);
        }
        foreach ($rawFilters as $key => $value) {
            if (!is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key) !== 1
                || !(is_string($value) || is_int($value) || is_float($value) || is_bool($value))) {
                throw AiModuleException::invalid(['filters' => [ErrorText::detail('ai_knowledge_filters_invalid')]]);
            }
            $filters[$key] = $value;
        }

        $redactedInput = $factory->redactor->redactArray([
            'scope' => $scope,
            'query' => $text,
            'limit' => $limit,
            'filters' => $filters,
        ]);
        $inputDigest = AiDigest::ofArguments($redactedInput);
        $grantedScopes = $this->grantedKnowledgeScopes($factory, $actorId);
        if ($grantedScopes === [] || !in_array($scope, $grantedScopes, true)) {
            $factory->toolAudit->record(new AiToolEvent(
                self::ORG_ID,
                $actorId,
                $requestId,
                KnowledgeSearchTool::NAME,
                AiToolTier::Read,
                AiToolOutcome::REJECTED,
                ErrorCodeRegistry::PERMISSION_DENIED,
                $inputDigest,
                hash('sha256', '{}'),
                (int) round((microtime(true) - $started) * 1000),
            ));
            throw AiModuleException::denied();
        }

        $payload = $this->redactKnowledgePayload($factory, [
            'hits' => AiKnowledgeService::citations($factory->knowledge->search(
                new AiKnowledgeQuery(self::ORG_ID, [$scope], $text, $limit, $filters),
            )),
        ]);
        $factory->toolAudit->record(new AiToolEvent(
            self::ORG_ID,
            $actorId,
            $requestId,
            KnowledgeSearchTool::NAME,
            AiToolTier::Read,
            AiToolOutcome::SUCCEEDED,
            null,
            $inputDigest,
            AiDigest::ofArguments($payload),
            (int) round((microtime(true) - $started) * 1000),
        ));

        return $payload;
    }

    /** @return array<string, mixed> */
    private function documents(AiModuleFactory $factory, int $actorId, string $requestId, string $pathId): array
    {
        $started = microtime(true);
        $collectionId = AiInput::pathId($pathId, 'collection_id');
        $input = ['collection_id' => (string) $collectionId];
        $collection = $this->visibleKnowledgeCollection($factory, $actorId, $collectionId);
        $payload = $this->redactKnowledgePayload($factory, ['items' => $factory->knowledge->documents(self::ORG_ID, $collection->id)]);
        $this->recordKnowledgeAudit(
            $factory,
            $actorId,
            $requestId,
            'knowledge_documents',
            AiToolTier::Read,
            AiToolOutcome::SUCCEEDED,
            null,
            $input,
            $payload,
            $started,
        );

        return $payload;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function ingestDocument(AiModuleFactory $factory, int $actorId, string $requestId, string $pathId, array $body): array
    {
        $started = microtime(true);
        $collectionId = AiInput::pathId($pathId, 'collection_id');
        $collection = $this->visibleKnowledgeCollection($factory, $actorId, $collectionId);
        $title = AiInput::text($body, 'title', 255);
        $content = $body['content'] ?? null;
        if (!is_string($content) || trim($content) === '') {
            throw AiModuleException::invalid(['content' => [ErrorText::detail('field_required')]]);
        }
        if (strlen($content) > AiKnowledgeDocument::MAX_CONTENT_BYTES) {
            throw AiModuleException::invalid(['content' => [ErrorText::detail('length_limit_exceeded')]]);
        }
        if ($title === null) {
            throw AiModuleException::invalid(['title' => [ErrorText::detail('field_required')]]);
        }
        $sourceKey = AiInput::text($body, 'source_key', 191, false)
            ?? 'manual-' . substr(hash('sha256', $collectionId . '|' . $title), 0, 32);
        $sourceUri = AiInput::text($body, 'source_uri', 512, false) ?? '';
        if ($sourceUri !== '' && preg_match('#^(https?://|/)[^\s<>"\x00-\x1F]*$#i', $sourceUri) !== 1) {
            throw AiModuleException::invalid(['source_uri' => [ErrorText::detail('field_format_invalid')]]);
        }
        $replace = $body['replace'] ?? false;
        if (!is_bool($replace)) {
            throw AiModuleException::invalid(['replace' => [ErrorText::detail('field_format_invalid')]]);
        }
        $metadata = [];
        $rawMetadata = $body['metadata'] ?? [];
        if (!is_array($rawMetadata)) {
            throw AiModuleException::invalid(['metadata' => [ErrorText::detail('field_format_invalid')]]);
        }
        foreach ($rawMetadata as $key => $value) {
            if (!is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key) !== 1
                || !(is_string($value) || is_int($value) || is_float($value) || is_bool($value))) {
                throw AiModuleException::invalid(['metadata' => [ErrorText::detail('field_format_invalid')]]);
            }
            $metadata[$key] = $value;
        }

        try {
            $document = new AiKnowledgeDocument($sourceKey, $title, $content, $sourceUri, $metadata, $replace);
        } catch (\InvalidArgumentException) {
            throw AiModuleException::invalid(['content' => [ErrorText::detail('ai_knowledge_document_invalid')]]);
        }
        try {
            $receipt = $factory->knowledge->upsertDocument(self::ORG_ID, $collection->id, $document);
        } catch (AiKnowledgeReplaceException) {
            throw AiModuleException::invalid(['replace' => [ErrorText::detail('ai_knowledge_document_replace_required')]]);
        }
        $payload = [
            'document_id' => (string) $receipt->documentId,
            'chunk_count' => $receipt->chunkCount,
            'changed' => $receipt->changed,
        ];
        $this->recordKnowledgeAudit(
            $factory,
            $actorId,
            $requestId,
            'knowledge_document_ingest',
            AiToolTier::Write,
            AiToolOutcome::SUCCEEDED,
            null,
            [
                'collection_id' => (string) $collectionId,
                'title' => $title,
                'source_key' => $sourceKey,
                'source_uri' => $sourceUri,
                'metadata' => $metadata,
                'content_bytes' => strlen($content),
            ],
            $payload,
            $started,
        );

        return $payload;
    }

    /** @return array<string, mixed> */
    private function chunkDetail(AiModuleFactory $factory, int $actorId, string $requestId, string $pathId): array
    {
        $started = microtime(true);
        $chunkId = AiInput::pathId($pathId, 'chunk_id');
        $detail = $factory->knowledge->readChunk(self::ORG_ID, $chunkId);
        if ($detail === null) {
            throw AiModuleException::notFound();
        }
        $grantedScopes = $this->grantedKnowledgeScopes($factory, $actorId);
        if (!in_array($detail['scope'], $grantedScopes, true)) {
            $this->recordKnowledgeAudit(
                $factory,
                $actorId,
                $requestId,
                'knowledge_chunk',
                AiToolTier::Read,
                AiToolOutcome::REJECTED,
                ErrorCodeRegistry::PERMISSION_DENIED,
                ['chunk_id' => (string) $chunkId],
                [],
                $started,
            );
            throw AiModuleException::denied();
        }
        $payload = $this->redactKnowledgePayload($factory, $detail);
        $this->recordKnowledgeAudit(
            $factory,
            $actorId,
            $requestId,
            'knowledge_chunk',
            AiToolTier::Read,
            AiToolOutcome::SUCCEEDED,
            null,
            ['chunk_id' => (string) $chunkId],
            $payload,
            $started,
        );

        return $payload;
    }

    private function visibleKnowledgeCollection(AiModuleFactory $factory, int $actorId, int $collectionId): AiKnowledgeCollection
    {
        $collection = $factory->knowledge->collection(self::ORG_ID, $collectionId);
        if (!$collection instanceof AiKnowledgeCollection) {
            throw AiModuleException::notFound();
        }
        if (!in_array($collection->scope, $this->grantedKnowledgeScopes($factory, $actorId), true)) {
            throw AiModuleException::denied();
        }

        return $collection;
    }

    /**
     * 知识库 HTTP 输出先整体脱敏，再只恢复服务端生成的结构编号。
     * 身份证号和手机号样式的正文、标题、元数据仍保持脱敏；metadata 键由业务方控制，不在里面恢复同名键。
     *
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function redactKnowledgePayload(AiModuleFactory $factory, array $payload): array
    {
        $redacted = $factory->redactor->redactArray($payload);
        $restored = self::restoreStructuralIds($redacted, $payload);
        if (!is_array($restored)) {
            return [];
        }
        $clean = [];
        foreach ($restored as $key => $item) {
            if (is_string($key)) {
                $clean[$key] = $item;
            }
        }

        return $clean;
    }

    private static function restoreStructuralIds(mixed $redacted, mixed $original): mixed
    {
        if (!is_array($redacted) || !is_array($original)) {
            return $redacted;
        }
        foreach ($redacted as $key => $item) {
            if (!array_key_exists($key, $original)) {
                continue;
            }
            $fresh = $original[$key];
            if (is_string($key) && isset(self::KNOWLEDGE_ID_KEYS[$key]) && (is_string($fresh) || is_int($fresh))) {
                $redacted[$key] = $fresh;
                continue;
            }
            if ($key === 'metadata') {
                continue;
            }
            if (is_array($item)) {
                $redacted[$key] = self::restoreStructuralIds($item, $fresh);
            }
        }

        return $redacted;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $output
     */
    private function recordKnowledgeAudit(
        AiModuleFactory $factory,
        int $actorId,
        string $requestId,
        string $tool,
        AiToolTier $tier,
        string $outcome,
        ?string $errorCode,
        array $input,
        array $output,
        float $started,
    ): void {
        $factory->toolAudit->record(new AiToolEvent(
            self::ORG_ID,
            $actorId,
            $requestId,
            $tool,
            $tier,
            $outcome,
            $errorCode,
            AiDigest::ofArguments($this->redactKnowledgePayload($factory, $input)),
            $output === [] ? hash('sha256', '{}') : AiDigest::ofArguments($this->redactKnowledgePayload($factory, $output)),
            (int) round((microtime(true) - $started) * 1000),
        ));
    }

    /** @return list<string> */
    private function grantedKnowledgeScopes(AiModuleFactory $factory, int $actorId): array
    {
        $scopes = [];
        foreach ($factory->usableAgents(self::ORG_ID, $actorId) as $agent) {
            foreach ($agent->knowledgeScopes as $scope) {
                $scopes[$scope] = true;
            }
        }

        return array_keys($scopes);
    }

    /** @return array{status:int,body:array<string,mixed>} */
    private function deleteProvider(AiModuleFactory $factory, int $actorId, string $pathId, string $requestId): array
    {
        $factory->providers->delete(self::ORG_ID, $actorId, AiInput::pathId($pathId, 'provider_id'));

        return ApiOutcome::ok(new \stdClass(), $requestId);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{status:int,body:array<string,mixed>}
     */
    private function renameConversation(AiModuleFactory $factory, int $actorId, string $pathId, array $body, string $requestId): array
    {
        $factory->conversations->rename(self::ORG_ID, $actorId, AiInput::pathId($pathId, 'conversation_id'), $body);

        return ApiOutcome::ok(new \stdClass(), $requestId);
    }

    /** @return array{status:int,body:array<string,mixed>} */
    private function deleteConversation(AiModuleFactory $factory, int $actorId, string $pathId, string $requestId): array
    {
        $factory->conversations->delete(self::ORG_ID, $actorId, AiInput::pathId($pathId, 'conversation_id'));

        return ApiOutcome::ok(new \stdClass(), $requestId);
    }

    /**
     * 幂等重试重新生成回答：按精确消息编号剪掉这一逻辑提问此前各次生成内容，之后产生的无关轮次完整保留。
     *
     * @param list<array{id?:string,role:string,content:string,request_id?:string}> $history
     * @param list<string> $messageIds
     *
     * @return list<array{id?:string,role:string,content:string,request_id?:string}>
     */
    private static function dropRetriedGeneration(array $history, array $messageIds): array
    {
        $drop = array_fill_keys($messageIds, true);
        if ($drop === []) {
            return $history;
        }
        $items = [];
        foreach ($history as $item) {
            if (!isset($drop[$item['id'] ?? ''])) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /** @param array<string, mixed> $body */
    private static function hashStreamRequest(int $conversationId, array $body): string
    {
        $encoded = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            throw new \RuntimeException('stream idempotency payload encoding failed');
        }

        return hash('sha256', 'ai.conversation.stream|' . $conversationId . '|' . $encoded);
    }

    private function permit(AiModuleFactory $factory, int $actorId, string $permission): void
    {
        if (!$factory->permissions->inOrg(self::ORG_ID, $actorId) || !$factory->permissions->hasPermission(self::ORG_ID, $actorId, $permission)) {
            throw AiModuleException::denied();
        }
    }

    /** @return array{AiModuleFactory, PrincipalProvider} */
    private function runtime(RequestContextStore $contexts): array
    {
        if ($this->factory instanceof AiModuleFactory) {
            $principal = $this->principal ?? new SessionPrincipalProvider($this->factory->connection(), null, $contexts);

            return [$this->factory, $principal];
        }
        $kernel = BizKernel::fromWebman();
        if (!$kernel instanceof BizKernel) {
            throw new \RuntimeException('business database unavailable');
        }

        return [AiModuleFactory::fromConnection($kernel->connection), $this->principal ?? $kernel->principal];
    }

    /** @param array{status:int,body:array<string,mixed>} $outcome */
    private function send(array $outcome): Response
    {
        return new Response(
            $outcome['status'],
            ['Content-Type' => 'application/json; charset=utf-8'],
            json_encode($outcome['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
        );
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        $body = $request->post();
        $clean = [];
        if (is_array($body)) {
            foreach ($body as $key => $value) {
                if (is_string($key)) {
                    $clean[$key] = $value;
                }
            }
        }

        return $clean;
    }

    /** @return array<string, mixed> */
    private function query(Request $request): array
    {
        $query = $request->get();
        $clean = [];
        if (is_array($query)) {
            foreach ($query as $key => $value) {
                if (is_string($key)) {
                    $clean[$key] = $value;
                }
            }
        }

        return $clean;
    }
}
