<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SandWorkflow\OutboxRelay;
use SandWorkflow\TimeoutScan;

final class ContractSurfaceTest extends TestCase
{
    public function testOpenApiCopiesAndRouteSurfaceStayAligned(): void
    {
        $root = dirname(__DIR__, 2);
        $contract = (string) file_get_contents($root . '/contract/openapi.yaml');
        preg_match_all('/^  (\/api\/admin\/v1\/plugin\/sand-workflow\/[^:]+):$/m', $contract, $pathMatches);
        $paths = array_values(array_unique($pathMatches[1]));
        self::assertCount(20, $paths);
        preg_match_all('/^    (get|post|put|delete):$/m', $contract, $methodMatches);
        self::assertCount(25, $methodMatches[1]);

        $manifest = json_decode((string) file_get_contents($root . '/manifest.json'), true);
        self::assertIsArray($manifest);
        self::assertSame('0.2.0', $manifest['version']);
        self::assertSame('plugin-web/sand-workflow', $manifest['frontend']['entry']);
        self::assertCount(2, $manifest['menus']);
        self::assertCount(2, $manifest['cron_tasks']);
        self::assertFileDoesNotExist($root . '/plugin.json');
        self::assertTrue((new \ReflectionMethod(TimeoutScan::class, 'handle'))->isStatic());
        self::assertTrue((new \ReflectionMethod(OutboxRelay::class, 'handle'))->isStatic());

        $routeTable = (string) file_get_contents($root . '/config/route.generated.php');
        preg_match_all('/^Route::(?:get|post|put|delete)\(\'([^\']+)\'/m', $routeTable, $routeMatches);
        self::assertCount(25, $routeMatches[1]);
        foreach ($routeMatches[1] as $routePath) {
            self::assertStringStartsWith('/api/admin/v1/plugin/sand-workflow', $routePath);
        }
    }

    public function testFlowSchemaAllowsCopyRecipients(): void
    {
        $schema = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/schema/flow-schema.json'), true);
        self::assertIsArray($schema);
        self::assertArrayHasKey('cc', $schema['$defs']['node']['properties']);
    }
}
