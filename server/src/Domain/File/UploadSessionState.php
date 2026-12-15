<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\File;

/** 分片上传会话流转状态；终态不可再写分片。 */
enum UploadSessionState: string
{
    case Open = 'open';
    case Completed = 'completed';
    case Aborted = 'aborted';
    case Expired = 'expired';

    public function acceptsChunks(): bool
    {
        return $this === self::Open;
    }
}
