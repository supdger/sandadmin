<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\Mcp\Contract;

/**
 * 独立于发布历史目录的最新检查点信任边界。
 *
 * 实现必须从不能随历史快照一起回滚的可信来源读取最新值，禁止从待校验目录自行推导，
 * 也不能在来源不可用时退回旧检查点。发布端须在完整历史发布后同步推进该来源。
 */
interface TrustedHistoryCheckpointInterface
{
    /**
     * 返回 sequence（完整历史条目总数，空历史为 0）和 sha256（不含 signature 的
     * 清单经 SignedContractHistory::canonicalJson 规范化后的根摘要）。
     *
     * @return array<string, mixed>
     * @throws PublishedContractHistoryException 最新检查点不可用时抛出
     */
    public function latestCheckpoint(): array;
}
