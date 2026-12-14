<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/** 发号拒绝的固定原因；日志与指标只使用低基数枚举值。 */
enum SnowflakeUnavailableReason: string
{
    case NotMounted = 'not_mounted';
    case DuplicateMount = 'duplicate_mount';
    case ProcessChanged = 'process_changed';
    case Starting = 'starting';
    case WaitingClock = 'waiting_clock';
    case WindowExhausted = 'window_exhausted';
    case RenewFailed = 'renew_failed';
    case LeaseExpired = 'lease_expired';
    case ClockFault = 'clock_fault';
    case PrimaryUnavailable = 'primary_unavailable';
    case WatermarkLost = 'watermark_lost';
    case Frozen = 'frozen';
    case CommitUnknown = 'commit_unknown';
    case WitnessUnknown = 'witness_unknown';
    case Conflict = 'conflict';
    case NodeBusy = 'node_busy';
    case Stopped = 'stopped';
}
