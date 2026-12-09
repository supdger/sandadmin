<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

final class StreamOutput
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
        $writable = str_contains($mode, 'w') || str_contains($mode, 'a') || str_contains($mode, 'x')
            || str_contains($mode, 'c') || str_contains($mode, '+');
        if (!$writable) {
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
