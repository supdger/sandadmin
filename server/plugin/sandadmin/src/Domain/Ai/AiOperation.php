<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

enum AiOperation: string
{
    case Chat = 'chat';
    case Completion = 'completion';
    case Structured = 'structured';
}
