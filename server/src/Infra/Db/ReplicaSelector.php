<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

/** 首版单从选择器：只消费本次健康样本，不读取配置外状态。 */
final class ReplicaSelector
{
    public function select(ConnectionDefinition $definition, ReplicaSample $sample): ?ReplicaEndpoint
    {
        if (!$definition->hasReplica() || !$sample->usable($definition->maxLagSeconds)) {
            return null;
        }

        return new ReplicaEndpoint($definition->logicalName, $definition->targetDigest());
    }
}
