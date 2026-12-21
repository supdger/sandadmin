<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Org;

use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\PermissionRegistry;

/** 角色权限树回归：接口契约里的可授权动作必须真的能给角色勾上。 */
final class RolePermissionTreeTest extends TestCase
{
    public function testKnowledgeDocumentCreateIsGrantable(): void
    {
        $codes = [];
        foreach (PermissionRegistry::TREE as $menu) {
            foreach ($menu['actions'] as $action) {
                $codes[] = $menu['menu_key'] . ':' . $action['action'];
            }
        }

        self::assertContains(PermissionRegistry::AI_KNOWLEDGE_DOCUMENT_CREATE, $codes);
    }
}
