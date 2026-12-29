<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\Mcp\Contract;

/** 对外生产 MCP 预留的模块写档位。 */
enum WriteTier: string
{
    case ReadOnly = 'read_only';
    case DraftWrite = 'draft_write';
    case SudoApproval = 'sudo_approval';
}
