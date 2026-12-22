<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

/** 宿主允许签发插件连接身份的调度入口类型。 */
enum PluginExecutionEntrypoint: string
{
    case Http = 'http';
    case Task = 'task';
    case File = 'file';
    case Stream = 'stream';
}
