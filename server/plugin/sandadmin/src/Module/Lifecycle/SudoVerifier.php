<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Lifecycle;

/** 二次验证凭据核验接口（口令或 TOTP）与申请人资格复核。 */
interface SudoVerifier
{
    /**
     * 核验用户当前仍有效、仍为超管、authz_version 未变化且凭据正确。
     *
     * @param 'password'|'totp' $method
     */
    public function verify(int $userId, int $authzVersion, string $method, string $credential, \DateTimeImmutable $now): bool;

    /**
     * 列出用户当前可用的二次验证方式。
     *
     * @return list<'password'|'totp'>
     */
    public function availableMethods(int $userId): array;
}
