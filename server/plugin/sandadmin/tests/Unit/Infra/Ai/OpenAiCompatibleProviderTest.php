<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Ai;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Ai\AiInvocation;
use Sandadmin\Domain\Ai\AiMessage;
use Sandadmin\Domain\Ai\AiProviderException;
use Sandadmin\Domain\Ai\AiProviderKind;
use Sandadmin\Domain\Ai\AiProviderSpec;
use Sandadmin\Domain\Ai\AiRole;
use Sandadmin\Infra\Ai\OpenAiCompatibleProvider;
use Sandadmin\Tests\Support\RecordingOutboundClient;

/** OpenAI 兼容 wire：端点拼接、结构化请求模式、上游身份/用量/结束原因契约。 */
final class OpenAiCompatibleProviderTest extends TestCase
{
    public function testEndpointDoesNotDuplicateV1AndKeepsQuery(): void
    {
        $client = new RecordingOutboundClient(200, self::responseBody());
        $this->provider($client, 'http://127.0.0.1:8080/v1?region=test')->invoke(self::chatInvocation());

        self::assertSame('http://127.0.0.1:8080/v1/chat/completions?region=test', $client->lastRequest()->url);
    }

    public function testCompletionEndpointAppendsV1Once(): void
    {
        $client = new RecordingOutboundClient(200, self::responseBody('补全', true));
        $this->provider($client, 'http://127.0.0.1:8080/')->invoke(
            AiInvocation::completion(1, 'answer', 'hello', 10, 'req-completion'),
        );

        self::assertSame('http://127.0.0.1:8080/v1/completions', $client->lastRequest()->url);
    }

    public function testStructuredPayloadDoesNotForceOptionalFields(): void
    {
        $client = new RecordingOutboundClient(200, self::responseBody('{"id":1}'));
        $schema = [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['id'],
            'properties' => [
                'id' => ['type' => 'integer'],
                'note' => ['type' => 'string'],
            ],
        ];
        $result = $this->provider($client)->invoke(AiInvocation::structured(
            1,
            'answer',
            [new AiMessage(AiRole::User, 'hello')],
            $schema,
            10,
            'req-structured',
        ));

        self::assertSame(['id' => 1], $result->structured);
        $payload = json_decode((string) $client->lastRequest()->body, true);
        self::assertIsArray($payload);
        $responseFormat = $payload['response_format'] ?? null;
        self::assertIsArray($responseFormat);
        $jsonSchema = $responseFormat['json_schema'] ?? null;
        self::assertIsArray($jsonSchema);
        self::assertFalse($jsonSchema['strict'] ?? null);
    }

    public function testMismatchedUpstreamModelIsContractFailure(): void
    {
        $this->assertContractFailure(self::responseBody(model: 'model-b'));
    }

    public function testMissingUpstreamModelIsContractFailure(): void
    {
        $body = json_encode([
            'choices' => [[
                'message' => ['role' => 'assistant', 'content' => '回答'],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
        ]);
        self::assertIsString($body);
        $this->assertContractFailure($body);
    }

    /**
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    public static function malformedTokenCounts(): array
    {
        return [
            '负数 prompt' => [-1, 5],
            '小数 completion' => [10, 5.5],
            '字符串 prompt' => ['10', 5],
        ];
    }

    #[DataProvider('malformedTokenCounts')]
    public function testMalformedTokenCountsAreContractFailures(mixed $promptTokens, mixed $completionTokens): void
    {
        $this->assertContractFailure(self::responseBody(promptTokens: $promptTokens, completionTokens: $completionTokens));
    }

    public function testStructuredArrayIsContractFailure(): void
    {
        $schema = ['type' => 'object', 'additionalProperties' => false, 'properties' => ['name' => ['type' => 'string']]];
        $client = new RecordingOutboundClient(200, self::responseBody('[]'));
        try {
            $this->provider($client)->invoke(AiInvocation::structured(
                1,
                'answer',
                [new AiMessage(AiRole::User, 'hello')],
                $schema,
                10,
                'req-array',
            ));
            self::fail('数组结构化内容未被拒绝');
        } catch (AiProviderException $error) {
            self::assertSame(AiProviderException::CONTRACT, $error->failureKind());
        }
    }

    public function testZeroTokenUsageIsContractFailure(): void
    {
        $this->assertContractFailure(self::responseBody(promptTokens: 0, completionTokens: 0));
    }

    public function testFinishReasonIsPassedThrough(): void
    {
        $client = new RecordingOutboundClient(200, self::responseBody(finishReason: 'length'));
        $result = $this->provider($client)->invoke(self::chatInvocation());

        self::assertSame('length', $result->finishReason);
    }

    private function assertContractFailure(string $body): void
    {
        $client = new RecordingOutboundClient(200, $body);
        try {
            $this->provider($client)->invoke(self::chatInvocation());
            self::fail('畸形供应商响应未被拒绝');
        } catch (AiProviderException $error) {
            self::assertSame(AiProviderException::CONTRACT, $error->failureKind());
        }
    }

    private function provider(RecordingOutboundClient $client, string $endpoint = 'http://127.0.0.1:8080'): OpenAiCompatibleProvider
    {
        return new OpenAiCompatibleProvider(
            new AiProviderSpec('primary', AiProviderKind::Local, 'model-a', $endpoint, 1, 1),
            $client,
        );
    }

    private static function chatInvocation(): AiInvocation
    {
        return AiInvocation::chat(1, 'answer', [new AiMessage(AiRole::User, 'hello')], 10, 'req-chat');
    }

    private static function responseBody(
        string $content = '回答',
        bool $completion = false,
        mixed $promptTokens = 10,
        mixed $completionTokens = 5,
        string $model = 'model-a',
        string $finishReason = 'stop',
    ): string {
        $choice = $completion
            ? ['text' => $content, 'finish_reason' => $finishReason]
            : ['message' => ['role' => 'assistant', 'content' => $content], 'finish_reason' => $finishReason];
        $body = json_encode([
            'model' => $model,
            'choices' => [$choice],
            'usage' => ['prompt_tokens' => $promptTokens, 'completion_tokens' => $completionTokens],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($body)) {
            throw new \RuntimeException('测试响应编码失败');
        }

        return $body;
    }
}
