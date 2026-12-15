<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 4) . '/tools/check-route-permission.php';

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

    public function testHealthControllerLiveCarriesProbeEvidence(): void
    {
        // 真实接线回归：handler 源码必须含门禁可识别的调用形态
        $source = file_get_contents(dirname(__DIR__, 4) . '/server/src/Http/HealthController.php');
        self::assertIsString($source);
        self::assertTrue(hasLivenessProbeCall($source));
    }

    public function testHealthControllerReleaseCarriesProbeEvidence(): void
    {
        $source = file_get_contents(dirname(__DIR__, 4) . '/server/src/Http/HealthController.php');
        self::assertIsString($source);
        self::assertTrue(hasReleaseProbeCall($source));
    }

    public function testSignedObjectDownloadCarriesPublicGuardEvidence(): void
    {
        $root = dirname(__DIR__, 4);
        $controller = file_get_contents($root . '/server/app/controller/FileController.php');
        $handler = file_get_contents($root . '/server/src/Application/File/FileObjectHttp.php');
        self::assertIsString($controller);
        self::assertIsString($handler);
        self::assertTrue(hasSignedDownloadEvidence($controller . "
" . $handler));
        self::assertFalse(hasSignedDownloadEvidence('$signer->verify($key, $expires, $signature, $now);'));
    }

    public function testHealthControllerReadyCarriesProbeEvidence(): void
    {
        $source = file_get_contents(dirname(__DIR__, 4) . '/server/src/Http/HealthController.php');
        self::assertIsString($source);
        self::assertTrue(hasReadyProbeCall($source));
    }
}
