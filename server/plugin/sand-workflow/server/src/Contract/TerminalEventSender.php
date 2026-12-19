<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Contract;

/** 审批终态事件的真实投递出口；实现方必须把事件正文与签名头一起发给业务插件。 */
interface TerminalEventSender
{
    /**
     * @param array<string, mixed> $event 已 canonical JSON 编码前的事件对象
     * @param array<string, string> $headers 签名、事件键、时间戳等投递头
     * @param string $body canonical JSON 正文，验签必须按这个字节串计算
     */
    public function send(array $event, array $headers, string $body): void;
}
