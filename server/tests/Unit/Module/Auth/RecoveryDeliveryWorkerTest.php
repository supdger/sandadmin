<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Auth;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Auth\RecoveryQueueCipher;

final class RecoveryDeliveryWorkerTest extends TestCase
{
    public function testWorkerUsesBoundedPersistentOutbox(): void
    {
        $root = dirname(__DIR__, 4);
        $worker = file_get_contents($root . '/src/Module/Auth/RecoveryDeliveryWorker.php');
        self::assertIsString($worker);
        self::assertStringContainsString('private const BATCH_LIMIT = 20;', $worker);
        self::assertStringContainsString('private const MAX_ATTEMPTS = 5;', $worker);
        self::assertStringContainsString('sending', $worker);
        self::assertStringContainsString('pending', $worker);
        self::assertStringContainsString('next_retry_time', $worker);
        self::assertStringContainsString('purgeFinished', $worker);
    }

    public function testCipherReopensOnlyUntouchedEnvelope(): void
    {
        $cipher = new RecoveryQueueCipher(str_repeat('q', SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $envelope = $cipher->seal('email', 'user@example.com', 'proof-value');

        self::assertStringNotContainsString('user@example.com', $envelope);
        self::assertStringNotContainsString('proof-value', $envelope);
        self::assertSame(
            ['channel' => 'email', 'target' => 'user@example.com', 'proof' => 'proof-value'],
            $cipher->open($envelope),
        );
        self::assertNull($cipher->open(substr_replace($envelope, 'A', -2, 1)));
        self::assertNull($cipher->open('plain-text'));
    }

    public function testCipherCarriesIntakeRequestWithoutProof(): void
    {
        $cipher = new RecoveryQueueCipher(str_repeat('r', SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $envelope = $cipher->seal('email', 'account-name', '');

        self::assertSame(['channel' => 'email', 'target' => 'account-name', 'proof' => ''], $cipher->open($envelope));
    }
}
