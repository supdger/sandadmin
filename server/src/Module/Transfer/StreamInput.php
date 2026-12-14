<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

final class StreamInput
{
    /** @var resource */
    private mixed $stream;

    /** @param resource $stream */
    public function __construct(mixed $stream)
    {
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw TransferException::invalidStream();
        }
        $mode = stream_get_meta_data($stream)['mode'];
        if (!str_contains($mode, 'r') && !str_contains($mode, '+')) {
            throw TransferException::invalidStream();
        }
        $this->stream = $stream;
    }

    /** @return resource */
    public function resource(): mixed
    {
        return $this->stream;
    }
}
