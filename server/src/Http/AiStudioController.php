<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Ai\AiException;
use Sandadmin\Domain\Ai\AiInvocation;
use Sandadmin\Domain\Ai\AiMessage;
use Sandadmin\Domain\Ai\AiProviderKind;
use Sandadmin\Domain\Ai\AiProviderSpec;
use Sandadmin\Domain\Ai\AiRole;
use Sandadmin\Infra\Ai\EnvAiCredentials;
use Sandadmin\Infra\Ai\OpenAiCompatibleProvider;
use Sandadmin\Infra\Http\CurlOutboundClient;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgSql;
use support\Request;
use support\Response;
use Throwable;

/** SandAI 对话工作台：会话与消息真实落库，模型只走显式配置的 HTTPS OpenAI 兼容端点。 */
final class AiStudioController
{
    private const SCENE = 'studio';

    private readonly RequestContextStore $contexts;

    public function __construct(?RequestContextStore $contexts = null)
    {
        $this->contexts = $contexts ?? new RequestContextStore();
    }

    public function conversations(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $this->requirePermission($kernel, $request, 'ai:studio:index');
            $orgId = $this->orgId();
            [$page, $pageSize] = $this->pageQuery($request);
            $total = OrgSql::int($kernel->connection->fetchOne(
                'SELECT COUNT(*) FROM sand_ai_conversation WHERE org_id = ? AND user_id = ?',
                [$orgId, $actor->userId],
            ));
            $rows = $kernel->connection->fetchAllAssociative(
                'SELECT id, title, state, message_count, create_time, update_time FROM sand_ai_conversation WHERE org_id = ? AND user_id = ? ORDER BY update_time DESC, id DESC LIMIT ' . $pageSize . ' OFFSET ' . (($page - 1) * $pageSize),
                [$orgId, $actor->userId],
            );
            $items = [];
            foreach ($rows as $row) {
                $items[] = $this->conversationItem($row);
            }

            return ApiOutcome::ok(['items' => $items, 'total' => $total, 'page' => $page, 'page_size' => $pageSize], $requestId);
        });
    }

    public function createConversation(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $this->requirePermission($kernel, $request, 'ai:studio:write');
            $body = $this->body($request);
            $title = trim(is_string($body['title'] ?? null) ? $body['title'] : '');
            if ($title === '') {
                $title = ErrorText::detail('ai_new_conversation');
            }
            if (mb_strlen($title) > 80) {
                throw OrgException::invalid(['title' => [ErrorText::detail('field_invalid')]]);
            }
            $id = SnowflakeRuntime::next();
            $orgId = $this->orgId();
            $kernel->connection->executeStatement(
                'INSERT INTO sand_ai_conversation (id, org_id, user_id, title, state, message_count) VALUES (?, ?, ?, ?, ?, ?)',
                [$id, $orgId, $actor->userId, $title, 'active', 0],
            );
            $row = $kernel->connection->fetchAssociative(
                'SELECT id, title, state, message_count, create_time, update_time FROM sand_ai_conversation WHERE org_id = ? AND id = ?',
                [$orgId, $id],
            );
            if (!is_array($row)) {
                throw new \RuntimeException('AI conversation persistence inconsistent');
            }

            return ApiOutcome::ok($this->conversationItem($row), $requestId);
        });
    }

    public function messages(Request $request, string $conversation_id): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId) use ($conversation_id): array {
            $actor = $this->requirePermission($kernel, $request, 'ai:studio:index');
            $conversation = $this->requireConversation($kernel, $conversation_id, $actor->userId);
            $rows = $kernel->connection->fetchAllAssociative(
                'SELECT id, conversation_id, role, content, a2ui_surface_id, create_time FROM sand_ai_message WHERE org_id = ? AND conversation_id = ? ORDER BY id ASC LIMIT 500',
                [$this->orgId(), OrgSql::int($conversation['id'] ?? null)],
            );
            $items = [];
            foreach ($rows as $row) {
                $items[] = $this->messageItem($kernel, $row);
            }

            return ApiOutcome::ok(['items' => $items], $requestId);
        });
    }

    public function streamMessage(Request $request, string $conversation_id): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if ($kernel === null) {
                return $this->streamError($requestId, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR));
            }
            $actor = $this->requirePermission($kernel, $request, 'ai:studio:write');
            $conversation = $this->requireConversation($kernel, $conversation_id, $actor->userId);
            $body = $this->body($request);
            $content = trim(is_string($body['content'] ?? null) ? $body['content'] : '');
            if ($content === '' || mb_strlen($content) > 8000 || !mb_check_encoding($content, 'UTF-8')) {
                return $this->streamError($requestId, ErrorText::detail('ai_content_required'));
            }
            $orgId = $this->orgId();
            $conversationId = OrgSql::int($conversation['id'] ?? null);
            $userMessageId = $this->appendMessage($kernel, $orgId, $conversationId, 'user', $content, null);
            $this->touchConversation($kernel, $orgId, $conversationId, $actor->userId);

            $historyRows = $kernel->connection->fetchAllAssociative(
                'SELECT role, content FROM sand_ai_message WHERE org_id = ? AND conversation_id = ? AND create_time > ? ORDER BY id ASC LIMIT 80',
                [$orgId, $conversationId, is_string($conversation['context_clear_time'] ?? null) && trim((string) $conversation['context_clear_time']) !== '' ? (string) $conversation['context_clear_time'] : '1970-01-01 00:00:00'],
            );
            $messages = [new AiMessage(AiRole::System, ErrorText::detail('ai_system_prompt'))];
            foreach ($historyRows as $row) {
                $role = AiRole::tryFrom(OrgSql::str($row['role'] ?? null));
                $text = OrgSql::str($row['content'] ?? null);
                if ($role instanceof AiRole && $text !== '') {
                    $messages[] = new AiMessage($role, $text);
                }
            }

            $result = $this->provider()->invoke(
                AiInvocation::chat($orgId, self::SCENE, $messages, $this->maxOutputTokens(), $requestId)->withTimeout($this->timeoutMs()),
            );
            if (trim($result->content) === '') {
                throw new AiException('AI provider returned empty content', 'AI_EMPTY_RESULT');
            }
            $assistantMessageId = $this->appendMessage($kernel, $orgId, $conversationId, 'assistant', $result->content, null);
            $this->touchConversation($kernel, $orgId, $conversationId, $actor->userId);
            $assistantRow = $kernel->connection->fetchAssociative(
                'SELECT id, conversation_id, role, content, a2ui_surface_id, create_time FROM sand_ai_message WHERE org_id = ? AND id = ?',
                [$orgId, $assistantMessageId],
            );
            if (!is_array($assistantRow)) {
                throw new \RuntimeException('AI message persistence inconsistent');
            }
            $item = $this->messageItem($kernel, $assistantRow);
            $lines = [];
            foreach (mb_str_split($result->content, 24) as $part) {
                $lines[] = $this->line(['type' => 'delta', 'text' => $part]);
            }
            $lines[] = $this->line(['type' => 'done', 'message' => $item]);

            return new Response(200, ['Content-Type' => 'application/x-ndjson; charset=utf-8', 'X-Request-Id' => $requestId], implode('', $lines));
        } catch (OrgException $error) {
            return $this->streamError($requestId, $error->getMessage());
        } catch (Throwable $error) {
            error_log('AiStudioController stream 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->streamError($requestId, ErrorText::detail('ai_unavailable'));
        }
    }

    public function clearContext(Request $request, string $conversation_id): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId) use ($conversation_id): array {
            $actor = $this->requirePermission($kernel, $request, 'ai:studio:clear');
            $conversation = $this->requireConversation($kernel, $conversation_id, $actor->userId);
            $kernel->connection->executeStatement(
                'UPDATE sand_ai_conversation SET context_clear_time = CURRENT_TIMESTAMP, update_time = CURRENT_TIMESTAMP WHERE org_id = ? AND id = ? AND user_id = ?',
                [$this->orgId(), OrgSql::int($conversation['id'] ?? null), $actor->userId],
            );

            return ApiOutcome::ok([], $requestId);
        });
    }

    public function action(Request $request, string $conversation_id): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId) use ($conversation_id): array {
            $actor = $this->requirePermission($kernel, $request, 'ai:studio:write');
            $conversation = $this->requireConversation($kernel, $conversation_id, $actor->userId);
            $body = $this->body($request);
            $name = trim(is_string($body['name'] ?? null) ? $body['name'] : '');
            if ($name === '' || mb_strlen($name) > 128 || preg_match('/^[a-z][a-z0-9_.:-]{0,127}$/', $name) !== 1) {
                throw OrgException::invalid(['name' => [ErrorText::detail('field_required')]]);
            }
            $text = trim(is_string($body['user_message'] ?? null) ? $body['user_message'] : '');
            $surface = '';
            $context = is_array($body['context'] ?? null) ? $body['context'] : [];
            if (is_string($context['surface_id'] ?? null)) {
                $surface = mb_substr($context['surface_id'], 0, 128);
            }
            if ($text === '') {
                $text = $name;
            }
            if (mb_strlen($text) > 8000 || !mb_check_encoding($text, 'UTF-8')) {
                throw OrgException::invalid(['user_message' => [ErrorText::detail('field_invalid')]]);
            }
            $orgId = $this->orgId();
            $conversationId = OrgSql::int($conversation['id'] ?? null);
            $this->appendMessage($kernel, $orgId, $conversationId, 'user', $text, $surface === '' ? null : $surface);
            $this->touchConversation($kernel, $orgId, $conversationId, $actor->userId);

            return ApiOutcome::ok([], $requestId);
        });
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function conversationItem(array $row): array
    {
        return [
            'id' => (string) OrgSql::int($row['id'] ?? null),
            'title' => OrgSql::str($row['title'] ?? null),
            'state' => OrgSql::str($row['state'] ?? null),
            'message_count' => OrgSql::int($row['message_count'] ?? null),
            'update_time' => OrgSql::time($row['update_time'] ?? null),
            'create_time' => OrgSql::time($row['create_time'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function messageItem(BizKernel $kernel, array $row): array
    {
        $messageId = OrgSql::int($row['id'] ?? null);
        $toolRows = $kernel->connection->fetchAllAssociative(
            'SELECT id, name, state, summary, detail, create_time, finish_time FROM sand_ai_tool_call WHERE org_id = ? AND message_id = ? ORDER BY id ASC',
            [$this->orgId(), $messageId],
        );
        $toolCalls = [];
        foreach ($toolRows as $tool) {
            $toolCalls[] = [
                'id' => (string) OrgSql::int($tool['id'] ?? null),
                'name' => OrgSql::str($tool['name'] ?? null),
                'state' => OrgSql::str($tool['state'] ?? null),
                'summary' => OrgSql::str($tool['summary'] ?? null),
                'detail' => is_string($tool['detail'] ?? null) ? $tool['detail'] : null,
                'create_time' => OrgSql::time($tool['create_time'] ?? null),
                'finish_time' => is_string($tool['finish_time'] ?? null) ? OrgSql::time($tool['finish_time']) : null,
            ];
        }

        return [
            'id' => (string) $messageId,
            'conversation_id' => (string) OrgSql::int($row['conversation_id'] ?? null),
            'role' => OrgSql::str($row['role'] ?? null),
            'content' => OrgSql::str($row['content'] ?? null),
            'a2ui_surface_id' => is_string($row['a2ui_surface_id'] ?? null) && $row['a2ui_surface_id'] !== '' ? $row['a2ui_surface_id'] : null,
            'tool_calls' => $toolCalls,
            'create_time' => OrgSql::time($row['create_time'] ?? null),
        ];
    }

    /** @return array<string, mixed> */
    private function requireConversation(BizKernel $kernel, string $rawId, int $userId): array
    {
        if (preg_match('/\A[1-9][0-9]*\z/', $rawId) !== 1) {
            throw OrgException::roleNotFound();
        }
        $row = $kernel->connection->fetchAssociative(
            'SELECT id, context_clear_time FROM sand_ai_conversation WHERE org_id = ? AND id = ? AND user_id = ? AND state = ?',
            [$this->orgId(), (int) $rawId, $userId, 'active'],
        );
        if (!is_array($row)) {
            throw OrgException::roleNotFound();
        }

        return $row;
    }

    private function appendMessage(BizKernel $kernel, int $orgId, int $conversationId, string $role, string $content, ?string $surfaceId): int
    {
        $id = SnowflakeRuntime::next();
        $kernel->connection->executeStatement(
            'INSERT INTO sand_ai_message (id, org_id, conversation_id, role, content, a2ui_surface_id) VALUES (?, ?, ?, ?, ?, ?)',
            [$id, $orgId, $conversationId, $role, $content, $surfaceId],
        );

        return $id;
    }

    private function touchConversation(BizKernel $kernel, int $orgId, int $conversationId, int $userId): void
    {
        $kernel->connection->executeStatement(
            'UPDATE sand_ai_conversation SET message_count = message_count + 1, update_time = CURRENT_TIMESTAMP WHERE org_id = ? AND id = ? AND user_id = ?',
            [$orgId, $conversationId, $userId],
        );
    }

    private function provider(): OpenAiCompatibleProvider
    {
        $config = function_exists('config') ? config('ai') : null;
        $config = is_array($config) ? $config : [];
        $endpoint = trim(is_string($config['endpoint'] ?? null) ? $config['endpoint'] : '');
        $model = trim(is_string($config['model'] ?? null) ? $config['model'] : '');
        if ($endpoint === '' || $model === '') {
            throw new AiException('AI provider endpoint is not configured', 'AI_PROVIDER_CONFIG');
        }
        $credential = trim(is_string($config['credential_ref'] ?? null) ? $config['credential_ref'] : '');
        $spec = new AiProviderSpec(
            'sand-openai',
            AiProviderKind::OpenAi,
            $model,
            $endpoint,
            is_numeric($config['input_cost_micros'] ?? null) ? (int) $config['input_cost_micros'] : 0,
            is_numeric($config['output_cost_micros'] ?? null) ? (int) $config['output_cost_micros'] : 0,
            strtoupper(is_string($config['currency'] ?? null) && preg_match('/^[A-Z]{3}$/', $config['currency']) === 1 ? $config['currency'] : 'USD'),
            $credential === '' ? null : $credential,
        );

        return new OpenAiCompatibleProvider($spec, CurlOutboundClient::fromConfig(), new EnvAiCredentials());
    }

    private function timeoutMs(): int
    {
        $config = function_exists('config') ? config('ai') : null;
        $raw = is_array($config) && is_numeric($config['timeout_ms'] ?? null) ? (int) $config['timeout_ms'] : 30000;

        return min(120000, max(1000, $raw));
    }

    private function maxOutputTokens(): int
    {
        $config = function_exists('config') ? config('ai') : null;
        $raw = is_array($config) && is_numeric($config['max_output_tokens'] ?? null) ? (int) $config['max_output_tokens'] : 2048;

        return max(256, $raw);
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        $raw = $request->rawBody();
        if (trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    private function orgId(): int
    {
        $orgId = (new OrgContextStore())->requireCurrent()->org()->orgId();
        if ($orgId === null || $orgId < 1) {
            throw OrgException::denied();
        }

        return $orgId;
    }

    private function requirePermission(BizKernel $kernel, Request $request, string $permission): OrgActor
    {
        $actor = $kernel->principal->resolve($request);
        if ($actor === null) {
            throw OrgException::unauthenticated();
        }
        if (!$actor->can($permission)) {
            throw OrgException::denied();
        }

        return $actor;
    }

    /** @return array{int, int} */
    private function pageQuery(Request $request): array
    {
        $page = is_numeric($request->get('page')) ? max(1, (int) $request->get('page')) : 1;
        $size = is_numeric($request->get('page_size')) ? (int) $request->get('page_size') : 20;

        return [$page, min(100, max(1, $size))];
    }

    /** @param array<string, mixed> $payload */
    private function line(array $payload): string
    {
        return (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }

    private function streamError(string $requestId, string $message): Response
    {
        return new Response(
            200,
            ['Content-Type' => 'application/x-ndjson; charset=utf-8', 'X-Request-Id' => $requestId],
            $this->line(['type' => 'error', 'message' => $message]),
        );
    }

    /** @param \Closure(BizKernel, Request, string): array{status: int, body: array<string, mixed>} $work */
    private function run(Request $request, \Closure $work): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if ($kernel === null) {
                return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId));
            }

            /** @var array{status: int, body: array<string, mixed>} $outcome */
            $outcome = $work->__invoke($kernel, $request, $requestId);

            return $this->send($outcome);
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (Throwable $error) {
            error_log('AiStudioController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId));
        }
    }

    /** @param array{status: int, body: array<string, mixed>} $outcome */
    private function send(array $outcome): Response
    {
        $requestId = $outcome['body']['request_id'] ?? '';

        return new Response(
            $outcome['status'],
            ['Content-Type' => 'application/json; charset=utf-8', 'X-Request-Id' => is_string($requestId) ? $requestId : ''],
            (string) json_encode($outcome['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }
}
