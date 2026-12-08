<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

interface ImportDedupeStore
{
    /** 原子认领幂等键；首次返回 true，重复返回 false。 */
    public function claim(string $orgKey, string $kind, string $hash): bool;

    /** 释放尚未写入成功的幂等认领；已写批次不得调用。 */
    public function release(string $orgKey, string $kind, string $hash): void;
}
