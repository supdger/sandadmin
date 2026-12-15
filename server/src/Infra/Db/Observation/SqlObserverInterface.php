<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Observation;

/** SQL 观测出口：实现方不得接收绑定值、DSN、凭据或原始 SQL。 */
interface SqlObserverInterface
{
    public function record(SqlEvent $event): void;
}
