<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\Mcp\Contract;

/**
 * 可信发布历史只读边界。
 *
 * 实现方必须把「完整可信历史不可用」和「模块从未发布」区分开：
 * 返回 null 只表示该模块确实没有已发布版本；历史缺失、损坏、被替换、版本回退或断档时
 * 必须抛 PublishedContractHistoryException，绝不能返回未经完整校验的数据。
 * 完整校验包含独立最新检查点、逐份原始 JSON 预检和全部相邻版本演进；每次读取须确认
 * 检查点仍与已校验快照一致，即使模块不存在也不能把过期快照解释为「从未发布」。
 */
interface PublishedContractHistoryInterface
{
    /**
     * 返回模块最新已发布契约；模块从未发布时返回 null。
     *
     * @return array<string, mixed>|null
     * @throws PublishedContractHistoryException 可信历史不可用或不完整时抛出
     */
    public function latestPublished(string $moduleId): ?array;
}
