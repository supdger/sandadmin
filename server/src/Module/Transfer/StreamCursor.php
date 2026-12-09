<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

use Sandadmin\Application\Error\ErrorText;

/** 单字符回退游标；字节数只在新读入时增加，回退字符不重复计数。 */
final class StreamCursor
{
    private ?string $pushback = null;

    private int $bytes = 0;

    public function __construct(private readonly StreamInput $input)
    {
    }

    public function next(): ?string
    {
        if ($this->pushback !== null) {
            $char = $this->pushback;
            $this->pushback = null;

            return $char;
        }
        $char = fgetc($this->input->resource());
        if ($char === false) {
            return null;
        }
        $this->bytes++;

        return $char;
    }

    public function back(string $char): void
    {
        if ($this->pushback !== null) {
            throw new \LogicException(ErrorText::detail('stream_cursor_one_character_rewind_only'));
        }
        $this->pushback = $char;
    }

    public function bytes(): int
    {
        return $this->bytes;
    }

    public function readNewline(string $char): string
    {
        if ($char === "\n") {
            return "\n";
        }
        $next = $this->next();
        if ($next === "\n") {
            return "\r\n";
        }
        if ($next !== null) {
            $this->back($next);
        }

        return "\r";
    }
}
