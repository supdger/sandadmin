<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Transfer;

use Sandadmin\Infra\File\CsvCellCodec;
use Sandadmin\Module\Transfer\ExportCellCodec;

final class CsvExportCodec implements ExportCellCodec
{
    public function encode(string $cell): string
    {
        if ($this->hasControlStart($cell)) {
            $cell = "'" . $cell;
        }

        return CsvCellCodec::encode($cell);
    }

    private function hasControlStart(string $cell): bool
    {
        if ($cell === '' || !mb_check_encoding($cell, 'UTF-8')) {
            return false;
        }

        return preg_match('/\A[\x00-\x20\pZ\p{Cc}\p{Cf}]/u', $cell) === 1;
    }
}
