<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\Stream\StreamSession;
use Sandadmin\Domain\Ai\AiToolContext;
use Sandadmin\Domain\Ai\AiToolSandbox;
use Sandadmin\Domain\Stream\StreamCloseReason;
use Sandadmin\Domain\Stream\StreamEvent;
use Sandadmin\Domain\Stream\StreamTicker;
use Sandadmin\Infra\Http\OutboundAddressGate;
use Sandadmin\Infra\Http\SseUpstreamConnection;

/** SSE 对话编排：上游分块 → 文本帧/工具帧/A2UI 帧 → 关流落库并撤掉全部定时与 socket。 */
final class AiStreamService
{
    public function __construct(
        private readonly AiConversationService $conversations,
        private readonly AiToolSandbox $sandbox,
        private readonly A2UiCardFactory $cards,
        private readonly OutboundAddressGate $gate,
        private readonly StreamTicker $ticker,
    ) {
    }

    /** @param list<array{role:string,content:string}> $history */
    public function start(
        StreamSession $session,
        AiProviderConfig $provider,
        string $secret,
        array $history,
        string $message,
        int $conversationId,
        int $orgId,
        int $actorId,
        string $requestId,
    ): void {
        try {
            $this->conversations->append($orgId, $actorId, $conversationId, [
                'role' => 'user',
                'content' => $message,
                'request_id' => $requestId,
            ]);
        } catch (\Throwable $error) {
            error_log('SandAI 用户消息落库失败 ' . $error::class . ': ' . $error->getMessage());
            $session->close(StreamCloseReason::Failed);
            return;
        }
        $parser = new AiSseParser();
        $decoder = new ProviderStreamDecoder($provider->driver);
        $answer = '';
        $promptTokens = 0;
        $completionTokens = 0;
        $providerDone = false;
        $settled = false;
        $timerId = null;
        $connection = null;
        $abortUpstream = static function (string $kind, string $detail): void {
        };
        $send = function (string $event, array $data) use ($session): bool {
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($json)) {
                return false;
            }

            return $session->send(new StreamEvent(null, $event, $json));
        };
        $finish = function (bool $upstreamFailed = false) use (&$answer, &$promptTokens, &$completionTokens, &$settled, $session, $send, $conversationId, $orgId, $actorId, $provider, $requestId): void {
            if ($settled) {
                return;
            }
            $settled = true;
            $persisted = true;
            try {
                $this->conversations->append($orgId, $actorId, $conversationId, [
                    'role' => 'assistant',
                    'content' => $answer,
                    'prompt_tokens' => $promptTokens,
                    'completion_tokens' => $completionTokens,
                    'provider' => $provider->name,
                    'model' => $provider->model,
                    'request_id' => $requestId,
                ]);
            } catch (\Throwable $error) {
                $persisted = false;
                error_log('SandAI 助手消息落库失败 ' . $error::class . ': ' . $error->getMessage());
            }
            if ($persisted) {
                $send->__invoke('done', [
                    'conversation_id' => (string) $conversationId,
                    'usage' => ['prompt_tokens' => $promptTokens, 'completion_tokens' => $completionTokens],
                ]);
            }
            $session->close($persisted && !$upstreamFailed ? StreamCloseReason::Completed : StreamCloseReason::Failed);
        };
        $onData = function (string $bytes) use ($parser, $decoder, $send, &$answer, &$promptTokens, &$completionTokens, &$providerDone, &$abortUpstream, $orgId, $actorId, $requestId): void {
            $frames = $parser->feed($bytes);
            if ($parser->isOverflowed()) {
                $abortUpstream->__invoke('transport', 'event_too_large');
                return;
            }
            if ($providerDone) {
                return;
            }
            foreach ($frames as $frame) {
                foreach ($decoder->feed($frame['event'], $frame['data']) as $chunk) {
                    if ($chunk->kind === 'text') {
                        $answer .= $chunk->text;
                        $send->__invoke('delta', ['text' => $chunk->text]);
                        continue;
                    }
                    if ($chunk->kind === 'usage') {
                        $promptTokens = max($promptTokens, $chunk->promptTokens);
                        $completionTokens = max($completionTokens, $chunk->completionTokens);
                        continue;
                    }
                    if ($chunk->kind === 'done') {
                        $providerDone = true;
                        continue;
                    }
                    if ($chunk->kind === 'error') {
                        $send->__invoke('error', ['message' => $chunk->error]);
                        continue;
                    }
                    if ($chunk->kind !== 'tool') {
                        continue;
                    }
                    $send->__invoke('tool_start', ['tool' => $chunk->tool, 'tool_call_id' => $chunk->toolCallId]);
                    $outcome = $this->sandbox->invoke(new AiToolContext($orgId, $actorId, $requestId), $chunk->tool, $chunk->arguments);
                    $send->__invoke('tool_result', [
                        'tool' => $chunk->tool,
                        'tool_call_id' => $chunk->toolCallId,
                        'state' => $outcome->state,
                        'error_code' => $outcome->errorCode,
                        'output' => $outcome->output,
                    ]);
                    if ($outcome->succeeded()) {
                        $card = $this->cards->toolCard($chunk->tool, $outcome->output);
                        $send->__invoke('a2ui', $card);
                        $answer .= ErrorText::detail('ai_tool_success_sentence', ['tool' => $chunk->tool]);
                    } else {
                        $answer .= ErrorText::detail('ai_tool_failure_sentence', [
                            'tool' => $chunk->tool,
                            'error_code' => $outcome->errorCode ?? 'UNKNOWN',
                        ]);
                    }
                }
            }
        };
        $onError = function (string $kind, string $detail, int $status) use ($send, $finish, &$answer): void {
            $send->__invoke('error', ['kind' => $kind, 'message' => self::upstreamMessage($detail, $status), 'status' => $status]);
            $answer .= ErrorText::detail('ai_upstream_failure_answer');
            $finish->__invoke(true);
        };
        $onDone = function () use ($send, $finish, &$answer, &$providerDone): void {
            if ($providerDone) {
                $finish->__invoke(false);
                return;
            }
            $send->__invoke('error', ['kind' => 'provider', 'message' => self::upstreamMessage('completion_missing', 0), 'status' => 0]);
            $answer .= ErrorText::detail('ai_upstream_failure_answer');
            $finish->__invoke(true);
        };
        try {
            $wire = AiProviderWire::request($provider, $secret, $history, $message);
            $connection = new SseUpstreamConnection(
                $wire['url'],
                'POST',
                $wire['headers'],
                $wire['body'],
                $this->gate,
                $onData,
                $onDone,
                $onError,
            );
            $abortUpstream = static function (string $kind, string $detail) use ($connection): void {
                $connection->abort($kind, $detail);
            };
        } catch (\Throwable $error) {
            error_log('SandAI 上游建流失败 ' . $error::class . ': ' . $error->getMessage());
            $send->__invoke('error', ['kind' => 'transport', 'message' => ErrorText::detail('ai_upstream_connect_failed'), 'status' => 0]);
            $session->close(StreamCloseReason::Failed);
            return;
        }
        $timerId = $this->ticker->every(0.05, function () use ($connection): void {
            $connection->tick();
        });
        $session->addCloseListener(function () use (&$timerId, $connection): void {
            if (is_int($timerId)) {
                $this->ticker->cancel($timerId);
                $timerId = null;
            }
            $connection->close();
        });
    }
    private static function upstreamMessage(string $detail, int $status): string
    {
        return match ($detail) {
            'timeout' => ErrorText::detail('ai_upstream_timeout'),
            'rate_limited' => ErrorText::detail('ai_upstream_rate_limited'),
            'bad_status' => ErrorText::detail('ai_upstream_bad_status', ['status' => (string) $status]),
            'closed_early' => ErrorText::detail('ai_upstream_closed_early'),
            'completion_missing' => ErrorText::detail('ai_upstream_completion_missing'),
            'event_too_large' => ErrorText::detail('ai_upstream_event_too_large'),
            'body_too_large' => ErrorText::detail('ai_upstream_body_too_large'),
            'tls_handshake' => ErrorText::detail('ai_upstream_tls_handshake'),
            'headers_too_large' => ErrorText::detail('ai_upstream_headers_too_large'),
            'chunk_invalid' => ErrorText::detail('ai_upstream_chunk_invalid'),
            'chunk_size_invalid' => ErrorText::detail('ai_upstream_chunk_size_invalid'),
            default => ErrorText::detail('ai_upstream_response_invalid'),
        };
    }
}
