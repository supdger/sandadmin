<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

/** 一次找回申请的后台工作。只保存账号与投递通道；验证码和令牌在 run() 内短期生成。 */
final readonly class RecoveryProofWork implements RecoveryWork
{
    public function __construct(
        private PasswordRecoveryService $service,
        private string $account,
        private string $channel,
        private PasswordResetDelivery $delivery,
    ) {
    }

    public function run(): void
    {
        $this->service->processProof($this->account, $this->channel, $this->delivery);
    }
}
