<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Tenancy;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Tenancy\DatabaseOrgContext;
use Sandadmin\Domain\Tenancy\OrgContextException;
use Sandadmin\Domain\Tenancy\OrgContextInterface;
use Sandadmin\Domain\Tenancy\OrgResolutionInput;
use Sandadmin\Domain\Tenancy\ShardResolverInterface;
use Sandadmin\Domain\Tenancy\TenantContextProviderInterface;
use Sandadmin\Infra\Tenancy\DbalOrgMembershipStore;

/** 数据库成员关系驱动的组织 provider；只给当前账号成员资格内的组织，绝不回落到无权组织。 */
final readonly class DbalTenantContextProvider implements TenantContextProviderInterface
{
    public function __construct(private Connection $connection)
    {
    }

    public function resolveOrg(OrgResolutionInput $input): OrgContextInterface
    {
        if ($input->userId === null || preg_match('/\A[1-9][0-9]*\z/', $input->userId) !== 1) {
            throw OrgContextException::required();
        }
        $rows = (new DbalOrgMembershipStore($this->connection))->memberships((int) $input->userId);
        $usable = [];
        $disabledRequested = false;
        foreach ($rows as $row) {
            $orgId = $row['org_id'];
            $orgKey = $row['org_key'];
            if ($orgId < 1 || $orgKey === '') {
                continue;
            }
            if ($input->requestedOrgId === $orgId && !$this->enabled($row['org_status'])) {
                $disabledRequested = true;
            }
            if (!$this->enabled($row['org_status']) || !$this->enabled($row['member_status'])) {
                continue;
            }
            $usable[] = [
                'id' => $orgId,
                'key' => $orgKey === ShardResolverInterface::DEFAULT_SHARD_KEY && $orgId !== 1 ? 'org_' . $orgId : $orgKey,
                'default' => $row['is_default'],
            ];
        }
        if ($input->requestedOrgId !== null) {
            foreach ($usable as $org) {
                if ($org['id'] === $input->requestedOrgId) {
                    return new DatabaseOrgContext($org['id'], $org['key']);
                }
            }
            if ($disabledRequested) {
                throw OrgContextException::disabled();
            }

            throw OrgContextException::forbidden();
        }
        if ($usable === []) {
            throw OrgContextException::forbidden();
        }
        foreach ($usable as $org) {
            if ($org['default']) {
                return new DatabaseOrgContext($org['id'], $org['key']);
            }
        }
        $first = $usable[0];

        return new DatabaseOrgContext($first['id'], $first['key']);
    }

    private function enabled(mixed $value): bool
    {
        return is_numeric($value) && (int) $value === 1;
    }

}
