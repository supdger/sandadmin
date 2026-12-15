<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/** 安全审计事件类型；新增类型只能追加，已落库取值不得改名。 */
enum AuditEventKind: string
{
    case Authentication = 'authentication';
    case PermissionChange = 'permission_change';
    case OrganizationSwitch = 'organization_switch';
    case HighRiskOperation = 'high_risk_operation';
    case ConfigurationChange = 'configuration_change';
    case SensitiveExport = 'sensitive_export';
}
