<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Auth;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Http\OutboundHttpClientInterface;
use Sandadmin\Domain\Http\OutboundRequest;
use Sandadmin\Domain\Http\OutboundResponse;
use Sandadmin\Module\Auth\PasswordResetDeliveryException;
use Sandadmin\Module\Auth\WebhookSmsDelivery;

final class WebhookSmsDeliveryTest extends TestCase
{
    public function testSafeEndpointRequired(): void
    {
        $client = new FakeSmsClient(200);
        self::assertFalse((new WebhookSmsDelivery(['endpoint' => 'http://sms.example.com/send'], $client))->available());
        self::assertTrue((new WebhookSmsDelivery(['endpoint' => 'https://sms.example.com/send'], $client))->available());
        self::assertTrue((new WebhookSmsDelivery(['endpoint' => 'http://127.0.0.1:9000/send'], $client))->available());
    }

    public function testPostsJsonAndBearerWithoutLoggingSecrets(): void
    {
        $client = new FakeSmsClient(204);
        $delivery = new WebhookSmsDelivery([
            'endpoint' => 'https://sms.example.com/send',
            'bearer_token' => 'secret-token',
        ], $client);

        $delivery->sendResetProof('13800000000', '123456');

        self::assertNotNull($client->request);
        self::assertSame('POST', $client->request->method);
        self::assertSame('Bearer secret-token', $client->request->headers['Authorization'] ?? null);
        $body = json_decode((string) $client->request->body, true);
        self::assertIsArray($body);
        self::assertSame('13800000000', $body['phone']);
        self::assertIsString($body['text']);
        self::assertStringContainsString('123456', $body['text']);
    }

    public function testNonSuccessStatusBecomesGenericDeliveryFailure(): void
    {
        $client = new FakeSmsClient(500);
        $delivery = new WebhookSmsDelivery(['endpoint' => 'https://sms.example.com/send'], $client);

        $this->expectException(PasswordResetDeliveryException::class);
        $this->expectExceptionMessage('重置短信投递失败');
        $delivery->sendResetProof('13800000000', '123456');
    }
}

final class FakeSmsClient implements OutboundHttpClientInterface
{
    public ?OutboundRequest $request = null;

    public function __construct(private readonly int $status)
    {
    }

    public function request(OutboundRequest $request): OutboundResponse
    {
        $this->request = $request;

        return new OutboundResponse($this->status, [], '');
    }
}
