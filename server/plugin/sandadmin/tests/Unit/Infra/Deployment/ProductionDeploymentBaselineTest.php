<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Deployment;

use PHPUnit\Framework\TestCase;

/** 部署回归：私有附件不能被旧 /uploads/ 静态路径直接取走。 */
final class ProductionDeploymentBaselineTest extends TestCase
{
    public function testLegacyUploadsUrlHasNoDefaultStaticServingPath(): void
    {
        $root = dirname(__DIR__, 7);
        $publicUploads = $root . '/server/public/uploads';

        self::assertFalse(is_link($publicUploads) || file_exists($publicUploads));

        foreach (['docs/deploy/nginx-sandadmin.conf', 'docs/deploy/baota-sandadmin.conf'] as $relative) {
            $content = file_get_contents($root . '/' . $relative);
            self::assertIsString($content);
            self::assertDoesNotMatchRegularExpression(
                '/location\s*(?:[~=*^]+\s*)?\/uploads(?:\s|\/|\{)/',
                $content,
                $relative . ' 不得恢复 /uploads/ 静态 location',
            );
        }
    }

    public function testDeploymentDocsRequireRemovingLegacyUploadsLocation(): void
    {
        $root = dirname(__DIR__, 7);
        foreach (['DEPLOYMENT.md', 'docs/deploy-production.md'] as $relative) {
            $content = file_get_contents($root . '/' . $relative);
            self::assertIsString($content);
            self::assertStringContainsString('/api/admin/v1/files/{file_id}/download', $content, $relative);
            self::assertStringContainsString('删除原有的 `/uploads/`', $content, $relative);
        }
    }

    public function testSecurityPolicyRequiresAuthenticatedPrivateFileDownload(): void
    {
        $root = dirname(__DIR__, 7);
        $content = file_get_contents($root . '/SECURITY.md');
        self::assertIsString($content);
        self::assertStringContainsString('私有附件只能经带鉴权的', $content);
        self::assertStringContainsString('/api/admin/v1/files/{file_id}/download', $content);
        self::assertStringContainsString('禁止通过 `/uploads/`', $content);
        self::assertStringContainsString('公开静态 alias 直出', $content);
        self::assertStringNotContainsString('如启用静态直出', $content);
        self::assertStringNotContainsString('必须使用仓库模板中的只读 alias', $content);
    }
}
