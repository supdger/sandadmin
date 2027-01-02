<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 插件派生运行状态（仅诊断展示，绝不覆盖持久 7 态）。
 */
enum PluginRuntimeState: string
{
    case Ready = 'ready';
    case Draining = 'draining';
    case Blocked = 'blocked';
    case FilesMissing = 'files_missing';
    case AssemblyMismatch = 'assembly_mismatch';
    case RecoveryRequired = 'recovery_required';
}
