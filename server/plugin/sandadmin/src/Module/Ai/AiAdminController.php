<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\Stream\StreamRuntime;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Ai\AiAgentSpec;
use Sandadmin\Domain\Ai\AiKnowledgeQuery;
use Sandadmin\Domain\Auth\RequestContext;
use Sandadmin\Domain\Stream\StreamCloseReason;
use Sandadmin\Domain\Stream\StreamLimitException;
use Sandadmin\Domain\Tenancy\SingleOrgContext;
use Sandadmin\Http\ApiOutcome;
use Sandadmin\Http\BizKernel;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Stream\SseStreamWriter;
use support\Request;
use support\Response;
use Workerman\Connection\TcpConnection;

/** SandAI 后台入口：身份走统一会话解析链并写入 RequestContext，权限逐次查真实库。 */
final class AiAdminController
{
    private const ORG_ID = SingleOrgContext::DEFAULT_ORG_ID;

    public function __construct(
        private readonly ?AiModuleFactory $factory = null,
        private readonly ?RequestContextStore $contexts = null,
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
        $context = $this->authenticatedContext($request, $contexts);
        $user = $context->user;
        if ($user === null) {
            return $this->send(ApiOutcome::fail(401, ErrorCodeRegistry::UNAUTHENTICATED, ErrorText::forCode('UNAUTHENTICATED'), [], $context->requestId));
        }
        $actorId = (int) $user->id;
        try {
            $factory = $this->factory();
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
            if ($promptWrite['reused'] && $promptWrite['request_id'] !== null) {
                $history = self::dropRetriedGeneration($history, $promptWrite['request_id']);
            }
            $writer = new SseStreamWriter($connection, $supervisor->profile()->backpressure());
            $session = $supervisor->open((string) $actorId, $user->authzVersion, $writer, $factory->streamProbe());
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
        } catch (StreamLimitException $error) {
            return $this->send(ApiOutcome::fail(429, $error->errorCode(), $error->getMessage(), [], $context->requestId));
        } catch (AiModuleException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $context->requestId));
        } catch (\Throwable $error) {
            error_log('AiAdminController 流式异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode('INTERNAL_ERROR'), [], $context->requestId));
        }
    }

    private function authenticatedContext(Request $request, RequestContextStore $contexts): RequestContext
    {
        $context = $contexts->ensure($request);
        if ($context->user !== null) {
            return $context;
        }
        $kernel = BizKernel::fromWebman();
        if ($kernel instanceof BizKernel) {
            $kernel->principal->resolve($request);

            return $contexts->ensure($request);
        }

        return $context;
    }

    private function run(Request $request, string $permission, string $action, string $pathId = ''): Response
    {
        $contexts = $this->contexts ?? new RequestContextStore();
        $context = $this->authenticatedContext($request, $contexts);
        try {
            if ($context->user === null) {
                throw new AiModuleException(ErrorText::forCode('UNAUTHENTICATED'), ErrorCodeRegistry::UNAUTHENTICATED, 401);
            }
            $actorId = (int) $context->user->id;
            $factory = $this->factory();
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
                'knowledge.collections' => ApiOutcome::ok(['items' => $this->collections($factory, $this->query($request))], $requestId),
                'knowledge.search' => ApiOutcome::ok($this->searchKnowledge($factory, $this->body($request)), $requestId),
                'conversations.update' => $this->renameConversation($factory, $actorId, $pathId, $this->body($request), $requestId),
                'conversations.destroy' => $this->deleteConversation($factory, $actorId, $pathId, $requestId),
                'conversations.messages' => ApiOutcome::ok(
                    $factory->conversations->messages(self::ORG_ID, $actorId, AiInput::pathId($pathId, 'conversation_id'), $this->query($request)),
                    $requestId,
                ),
                default => throw new \RuntimeException('unknown ai admin action'),
            };

            return $this->send($outcome);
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
     * @param array<string, mixed> $query
     *
     * @return list<array<string, mixed>>
     */
    private function collections(AiModuleFactory $factory, array $query): array
    {
        $scope = AiInput::text($query, 'scope', 64, false);
        if ($scope !== null && !AiKnowledgeQuery::isScope($scope)) {
            throw AiModuleException::invalid(['scope' => [ErrorText::detail('ai_knowledge_scope_invalid')]]);
        }
        $items = [];
        foreach ($factory->knowledge->collections(self::ORG_ID, $scope) as $collection) {
            $items[] = $collection->toArray();
        }

        return $items;
    }

    /**
     * 后台检索调试入口：作用域由调用方显式给出且必须合法，返回与对话 citation 帧同形的引用来源。
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function searchKnowledge(AiModuleFactory $factory, array $body): array
    {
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

        return ['hits' => AiKnowledgeService::citations($factory->knowledge->search(
            new AiKnowledgeQuery(self::ORG_ID, [$scope], $text, $limit, $filters),
        ))];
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
     * 幂等重试重新生成回答：只剪掉首次提问及其连续半截回答，之后产生的无关轮次完整保留。
     *
     * @param list<array{role:string,content:string,request_id?:string}> $history
     *
     * @return list<array{role:string,content:string,request_id?:string}>
     */
    private static function dropRetriedGeneration(array $history, string $requestId): array
    {
        $start = null;
        for ($index = count($history) - 1; $index >= 0; $index--) {
            $item = $history[$index];
            if ($item['role'] === 'user' && ($item['request_id'] ?? '') === $requestId) {
                $start = $index;
                break;
            }
        }
        if ($start === null) {
            return $history;
        }
        $end = $start + 1;
        while ($end < count($history) && $history[$end]['role'] === 'assistant') {
            $end++;
        }

        return array_merge(array_slice($history, 0, $start), array_slice($history, $end));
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

    private function factory(): AiModuleFactory
    {
        if ($this->factory instanceof AiModuleFactory) {
            return $this->factory;
        }
        $kernel = BizKernel::fromWebman();
        if (!$kernel instanceof BizKernel) {
            throw new \RuntimeException('business database unavailable');
        }

        return AiModuleFactory::fromConnection($kernel->connection);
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
