<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** 同来源键内容会覆盖旧切片，但调用方没有确认替换。 */
final class AiKnowledgeReplaceException extends \RuntimeException
{
}
