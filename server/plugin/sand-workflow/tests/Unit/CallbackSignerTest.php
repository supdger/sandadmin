<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SandWorkflow\Service\CallbackSigner;

final class CallbackSignerTest extends TestCase
{
    public function testSignedBodyVerifiesAndRejectsTampering(): void
    {
        $signer = new CallbackSigner();
        $signed = $signer->sign([
            'event_key' => 'evt-1',
            'payload' => ['b' => 2, 'a' => 1],
        ], 'secret', 'key-a', 1700000000);

        self::assertTrue($signer->verify($signed['body'], $signed['headers'], 'secret', 300, 1700000001));
        self::assertFalse($signer->verify($signed['body'] . ' ', $signed['headers'], 'secret', 300, 1700000001));
        self::assertFalse($signer->verify($signed['body'], $signed['headers'], 'wrong', 300, 1700000001));
        self::assertFalse($signer->verify($signed['body'], $signed['headers'], 'secret', 300, 1700001001));
    }

    public function testCanonicalJsonSortsObjectKeysButKeepsListOrder(): void
    {
        self::assertSame(
            '{"a":{"a":1,"b":2},"list":[{"c":3,"d":4}],"z":1}',
            CallbackSigner::canonicalJson(['z' => 1, 'a' => ['b' => 2, 'a' => 1], 'list' => [['d' => 4, 'c' => 3]]]),
        );
    }
}
