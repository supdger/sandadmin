<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/** 见证端发号域线性快照；deployments 键为 deployment_key，值含 mode/range。 */
final readonly class WitnessDomain
{
    /** @param array<string, array{allocation_mode:string,range_start:int,range_end:int}> $deployments */
    public function __construct(
        public string $domainKey,
        public int $generation,
        public string $state,
        public IdNodeTarget $target,
        public array $deployments,
    ) {
    }

    /** @return array{allocation_mode:string,range_start:int,range_end:int}|null */
    public function deployment(string $deploymentKey): ?array
    {
        return $this->deployments[$deploymentKey] ?? null;
    }
}
