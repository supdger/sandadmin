<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Sandadmin\Http\LivenessProbe;

/** 存活探针应答：固定形态——200 + JSON {status,message}，空文案回落 live。 */
final class LivenessProbeTest extends TestCase
{
    public function testRespondReturnsFixedShape(): void
    {
        $response = LivenessProbe::respond('probe-message');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json; charset=utf-8', $response->getHeader('Content-Type'));
        self::assertSame(
            ['status' => 'ok', 'message' => 'probe-message'],
            json_decode($response->rawBody(), true),
        );
    }

    public function testRespondFallsBackToLiveWhenMessageEmpty(): void
    {
        $response = LivenessProbe::respond('');

        $body = json_decode($response->rawBody(), true);
        self::assertIsArray($body);
        self::assertSame('live', $body['message'] ?? null);
    }
}
