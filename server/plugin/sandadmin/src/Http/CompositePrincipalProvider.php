<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Module\Org\OrgActor;

/** 按顺序尝试身份来源；任一来源给出操作人后不再回退。 */
final readonly class CompositePrincipalProvider implements PrincipalProvider
{
    /** @param list<PrincipalProvider> $providers */
    public function __construct(private array $providers)
    {
    }

    public function resolve(object $request): ?OrgActor
    {
        foreach ($this->providers as $provider) {
            $actor = $provider->resolve($request);
            if ($actor instanceof OrgActor) {
                return $actor;
            }
        }

        return null;
    }
}
