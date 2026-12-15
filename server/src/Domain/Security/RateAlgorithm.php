<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/** 限流算法；窗口值在两种算法里分别表示滑动窗口长度与令牌桶补满时长。 */
enum RateAlgorithm: string
{
    case SlidingWindow = 'sliding_window';
    case TokenBucket = 'token_bucket';
}
