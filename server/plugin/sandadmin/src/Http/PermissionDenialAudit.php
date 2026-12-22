<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgAudit;

/** 管理面竖向越权拒绝统一写持久业务审计；审计失败不掩盖原 403。 */
final class PermissionDenialAudit
{
    public static function record(
        BizKernel $kernel,
        OrgActor $actor,
        string $permission,
        string $requestId,
        ?string $ip,
        ?string $device,
    ): void {
        try {
            (new OrgAudit($kernel->connection))->record(
                $actor,
                'security',
                'permission-denied',
                ErrorText::detail('audit_permission_denied'),
                'permission',
                $permission,
                $permission,
                $requestId,
                $ip,
                $device,
                ['result' => 'denied', 'code' => ErrorCodeRegistry::PERMISSION_DENIED],
                false,
            );
        } catch (\Throwable $auditError) {
            error_log('接口越权拒绝审计失败 ' . $auditError::class . ': ' . $auditError->getMessage());
        }
    }
}
