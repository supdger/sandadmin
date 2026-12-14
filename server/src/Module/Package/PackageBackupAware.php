<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 成功升级的原始备份知情口。备份由包执行器按原位 rename 保管，
 * 生命周期后置钩子失败时用它恢复，保留原目录属主、属组与权限。
 */
interface PackageBackupAware
{
    public function retainedBackupPath(): ?string;
}
