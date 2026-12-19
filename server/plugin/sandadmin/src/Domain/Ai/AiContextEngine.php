<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/**
 * 上下文预算确定性裁剪：系统指令永远完整保留；普通轮次从新到旧装入，
 * 第一条放不下的旧轮次连同更早轮次整体丢弃；只有最新轮次本身过大时才从尾部截断。
 */
final readonly class AiContextEngine
{
    public function __construct(private AiTokenCounter $counter = new AiTokenCounter())
    {
    }

    /**
     * @param list<AiMessage> $messages
     *
     * @throws AiException 系统指令自身已经超过可用预算
     */
    public function fit(array $messages, AiBudget $budget): AiContextResult
    {
        if ($messages === []) {
            throw new AiException('AI 上下文不能为空', 'AI_CONTEXT_EMPTY');
        }
        $system = [];
        $turns = [];
        foreach ($messages as $message) {
            if ($message->role === AiRole::System) {
                $system[] = $message;
            } else {
                $turns[] = $message;
            }
        }
        $limit = $budget->inputLimit();
        $used = 0;
        foreach ($system as $message) {
            $used += $this->counter->messageCost($message);
        }
        if ($used > $limit) {
            throw new AiException('系统指令超过上下文可用预算', 'AI_CONTEXT_BUDGET');
        }

        $chosen = [];
        $dropped = 0;
        $clipped = 0;
        $lastIndex = count($turns) - 1;
        for ($index = $lastIndex; $index >= 0; $index--) {
            $message = $turns[$index];
            $cost = $this->counter->messageCost($message);
            $remaining = $limit - $used;
            if ($cost <= $remaining) {
                array_unshift($chosen, $message);
                $used += $cost;
                continue;
            }

            $keptCut = false;
            if ($index === $lastIndex) {
                $contentTokens = $remaining - AiTokenCounter::MESSAGE_OVERHEAD;
                $text = $this->counter->clipTail($message->content, $contentTokens);
                if ($text !== '') {
                    $cut = $message->withContent($text);
                    $cutCost = $this->counter->messageCost($cut);
                    if ($cutCost <= $remaining) {
                        array_unshift($chosen, $cut);
                        $used += $cutCost;
                        $clipped++;
                        $keptCut = true;
                    }
                }
            }
            $dropped += $keptCut ? $index : $index + 1;
            break;
        }

        $fitted = array_merge($system, $chosen);

        return new AiContextResult($fitted, $used, $dropped, $clipped);
    }
}
