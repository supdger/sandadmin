<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

/**
 * 人工登记的恢复点：运维把快照号 / PITR 位点 / 测试标识经 --recovery-point 传入。
 * 这里只验证不透明引用格式；格式合法不代表备份已经被验证可恢复。
 */
final class ManualRecoveryPoint implements RecoveryPointProvider
{
    public function __construct(private readonly string $reference)
    {
    }

    public function describe(): string
    {
        $reference = trim($this->reference);
        if (!self::validReference($reference)) {
            throw new \RuntimeException(
                '恢复点引用非法：拿不到可用恢复点，拒绝执行迁移'
            );
        }

        return $reference;
    }

    public static function validReference(string $reference): bool
    {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:\/-]{0,127}\z/', $reference) !== 1) {
            return false;
        }
        if (str_contains($reference, '://') || str_contains($reference, '..')) {
            return false;
        }
        if (str_starts_with($reference, '/') || preg_match('/[\x00-\x1F\x7F@]/', $reference) === 1) {
            return false;
        }

        return true;
    }
}
