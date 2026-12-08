<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Auth;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Auth\PasswordResetDelivery;
use Sandadmin\Module\Auth\RecoveryDeliveryWorker;
use Sandadmin\Module\Auth\RecoveryQueueCipher;

final class RecoveryDeliveryWorkerTest extends TestCase
{
    public function testHandleDispatchesOnlyCompletePayload(): void
    {
        $delivery = new class implements PasswordResetDelivery {
            /** @var list<array{target: string, proof: string}> */
            public array $sent = [];

            public function channel(): string
            {
                return 'email';
            }

            public function available(): bool
            {
                return true;
            }

            public function sendResetProof(string $target, string $proof): void
            {
                $this->sent[] = ['target' => $target, 'proof' => $proof];
            }
        };
        $cipher = new RecoveryQueueCipher(str_repeat('k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $worker = new RecoveryDeliveryWorker([$delivery], $cipher);
        $valid = $cipher->seal('email', 'user@example.com', 'proof-value');
        $wrongChannel = $cipher->seal('sms', '13800000000', '123456');
        $tampered = substr_replace($valid, 'A', -2, 1);

        $worker->handle(['envelope' => $valid]);
        $worker->handle(['envelope' => $wrongChannel]);
        $worker->handle(['envelope' => $tampered]);
        $worker->handle(['channel' => 'email', 'target' => 'plain@example.com', 'proof' => 'plain-proof']);
        $worker->handle('bad-payload');

        self::assertSame([['target' => 'user@example.com', 'proof' => 'proof-value']], $delivery->sent);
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
}
