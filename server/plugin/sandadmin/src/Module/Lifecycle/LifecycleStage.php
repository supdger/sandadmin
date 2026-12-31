<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Lifecycle;

/** 生命周期固定阶段标识；系统升级与插件生命周期共用，取值与迁移 0078 约束一致。 */
enum LifecycleStage: string
{
    case Check = 'check';
    case Backup = 'backup';
    case Download = 'download';
    case Switch = 'switch';
    case Verify = 'verify';
    case Validate = 'validate';
    case Stage = 'stage';
    case Migrate = 'migrate';
    case Assemble = 'assemble';
    case Activate = 'activate';
    case Drain = 'drain';
    case Recover = 'recover';
    case Cleanup = 'cleanup';
}
