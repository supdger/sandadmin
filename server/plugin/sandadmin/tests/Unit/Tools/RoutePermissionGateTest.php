<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 6) . '/tools/check-route-permission.php';

/**
 * 路由权限门禁的存活探针证据识别：只认 LivenessProbe::respond( 真实
 * 静态调用形态；注释、字符串、裸词、实例调用、别的方法一律不算。
 */
final class RoutePermissionGateTest extends TestCase
{
    public function testStaticCallRecognized(): void
    {
        self::assertTrue(hasLivenessProbeCall('return LivenessProbe::respond($message);'));
        self::assertTrue(hasLivenessProbeCall('return \Sandadmin\Http\LivenessProbe::respond($message);'));
        self::assertTrue(hasLivenessProbeCall('return Sandadmin\Http\LivenessProbe::respond($message);'));
        self::assertTrue(hasLivenessProbeCall("LivenessProbe::respond(\n    \$message\n);"));
    }

    public function testCommentMentionRejected(): void
    {
        self::assertFalse(hasLivenessProbeCall('// LivenessProbe::respond($message);'));
        self::assertFalse(hasLivenessProbeCall('/* LivenessProbe::respond($message); */'));
        self::assertFalse(hasLivenessProbeCall("/**\n * 走 LivenessProbe::respond(\n */\n\$x = 1;"));
    }

    public function testStringLiteralRejected(): void
    {
        self::assertFalse(hasLivenessProbeCall("\$x = 'LivenessProbe::respond(';"));
        self::assertFalse(hasLivenessProbeCall('$x = "LivenessProbe::respond($message)";'));
    }

    public function testBareWordAndOtherFormsRejected(): void
    {
        self::assertFalse(hasLivenessProbeCall('$probe = LivenessProbe::class;'));
        self::assertFalse(hasLivenessProbeCall('$probe->respond($message);'));
        self::assertFalse(hasLivenessProbeCall('LivenessProbe::reply($message);'));
        self::assertFalse(hasLivenessProbeCall('LivenessProbe::respond;'));
        self::assertFalse(hasLivenessProbeCall(''));
    }

    public function testReleaseProbeStaticCallRecognized(): void
    {
        self::assertTrue(hasReleaseProbeCall('return ReleaseProbe::respond($draining, $message);'));
        self::assertTrue(hasReleaseProbeCall('return Sandadmin\Http\ReleaseProbe::respond($draining, $message);'));
        self::assertFalse(hasReleaseProbeCall('// ReleaseProbe::respond($draining, $message);'));
        self::assertFalse(hasReleaseProbeCall('$probe->respond($draining, $message);'));
    }

    public function testReadyProbeStaticCallRecognized(): void
    {
        self::assertTrue(hasReadyProbeCall('return ReadinessProbe::respond($report, $message);'));
        self::assertTrue(hasReadyProbeCall('return Sandadmin\Http\ReadinessProbe::respond($report, $message);'));
        self::assertFalse(hasReadyProbeCall('// ReadinessProbe::respond($report, $message);'));
        self::assertFalse(hasReadyProbeCall('$probe->respond($report, $message);'));
    }

    public function testPluginHttpEntryShapeRecognizedOnlyForPluginGeneratedRoutes(): void
    {
        $route = "Route::get('/api/admin/v1/plugin/sand-sample/notes', PluginHttpEntry::callback('GET', '/api/admin/v1/plugin/sand-sample/notes', 'plugin\\\\sample\\\\app\\\\controller\\\\NoteController::index'));";

        self::assertTrue(routeShapeIsValid($route, true));
        self::assertFalse(routeShapeIsValid($route, false));
        self::assertCount(1, routeCallSites('<?php ' . $route));
    }

    public function testControllerArrayShapeRejectedInPluginGeneratedRoutes(): void
    {
        $route = "Route::get('/api/admin/v1/plugin/sand-sample/notes', [NoteController::class, 'index']);";

        self::assertTrue(routeShapeIsValid($route, false));
        self::assertFalse(routeShapeIsValid($route, true));
    }

    public function testGeneratedRouteSourceSeparatesHostAndSamplePlugin(): void
    {
        self::assertSame('host', generatedRouteSource('server/plugin/sandadmin/config/route.generated.php'));
        self::assertSame('sand-sample', generatedRouteSource('server/plugin/sand-sample/config/route.generated.php'));
    }

    public function testWrittenNamespacedHandlerUnescapesBeforeContractComparison(): void
    {
        self::assertSame(
            'plugin\\sandhello\\app\\controller\\NoteController::index',
            unescapePhpString('plugin\\\\sandhello\\\\app\\\\controller\\\\NoteController::index'),
        );
    }

    public function testFixtureGeneratedPluginRoutesKeepEntryShape(): void
    {
        $source = file_get_contents(dirname(__DIR__, 6) . '/server/plugin/sandadmin/tests/Fixtures/plugin/sand-hello/config/route.generated.php');
        self::assertIsString($source);
        $sites = routeCallSites($source);
        self::assertCount(2, $sites);
        foreach ($sites as $site) {
            self::assertTrue(routeShapeIsValid(substr($source, $site['offset']), true));
        }
    }

    public function testHealthControllerLiveCarriesProbeEvidence(): void
    {
        // 真实接线回归：handler 源码必须含门禁可识别的调用形态
        $source = file_get_contents(dirname(__DIR__, 6) . '/server/plugin/sandadmin/src/Http/HealthController.php');
        self::assertIsString($source);
        self::assertTrue(hasLivenessProbeCall($source));
    }

    public function testHealthControllerReleaseCarriesProbeEvidence(): void
    {
        $source = file_get_contents(dirname(__DIR__, 6) . '/server/plugin/sandadmin/src/Http/HealthController.php');
        self::assertIsString($source);
        self::assertTrue(hasReleaseProbeCall($source));
    }

    public function testHealthControllerReadyCarriesProbeEvidence(): void
    {
        $source = file_get_contents(dirname(__DIR__, 6) . '/server/plugin/sandadmin/src/Http/HealthController.php');
        self::assertIsString($source);
        self::assertTrue(hasReadyProbeCall($source));
    }
}
