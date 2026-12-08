<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Auth;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Auth\PasswordResetDelivery;
use Sandadmin\Module\Auth\RecoveryDeliveryWorker;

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
        $worker = new RecoveryDeliveryWorker([$delivery]);

        $worker->handle(['channel' => 'email', 'target' => 'user@example.com', 'proof' => 'proof-value']);
        $worker->handle(['channel' => 'email', 'target' => '', 'proof' => 'proof-value']);
        $worker->handle(['channel' => 'sms', 'target' => '13800000000', 'proof' => '123456']);
        $worker->handle('bad-payload');

        self::assertSame([['target' => 'user@example.com', 'proof' => 'proof-value']], $delivery->sent);
    }
}
