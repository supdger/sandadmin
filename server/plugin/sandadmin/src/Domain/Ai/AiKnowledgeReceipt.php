<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;


/** 文档入库结果；changed=false 表示正文与标题元数据都未变化，未重切片。 */
final readonly class AiKnowledgeReceipt
{
    public function __construct(
        public int $documentId,
        public int $chunkCount,
        public bool $changed,
    ) {
    }
}
