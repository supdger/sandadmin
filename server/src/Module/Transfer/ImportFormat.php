<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

enum ImportFormat: string
{
    case Csv = 'csv';
    case Json = 'json';

    public static function fromName(string $name): self
    {
        return self::tryFrom(strtolower($name)) ?? throw TransferException::invalidFormat($name);
    }
}
