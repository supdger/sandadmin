<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Module\Package\PackageSupplyChain;
use Sandadmin\Module\Package\PluginCompatibility;
use Sandadmin\Module\Package\PluginNamingGuard;
use Sandadmin\Module\Package\PluginPackageManifest;

/** N06 兼容判定、命名守卫与供应链校验单元测试。 */
final class PluginCompatibilityTest extends TestCase
{
    public function testDualDbProbePassesPg15Pg17AndMysql84(): void
    {
        $manifest = $this->parse([
            'app' => 'sand-probe',
            'version' => '1.0.0',
            'kernel_api_min' => '1.0.0',
            'databases' => ['pgsql', 'mysql'],
            'database_requirements' => [
                'pgsql' => ['min_version' => '15', 'extensions' => ['required' => [], 'optional' => []]],
                'mysql' => ['min_version' => '8.4', 'extensions' => ['required' => [], 'optional' => []]],
            ],
        ]);

        self::assertTrue(PluginCompatibility::evaluate($manifest, 'pgsql', '15.8')['ok']);
        self::assertTrue(PluginCompatibility::evaluate($manifest, 'pgsql', '17.2')['ok']);
        self::assertTrue(PluginCompatibility::evaluate($manifest, 'mysql', '8.4.3-log')['ok']);
    }

    public function testPgOnlyPluginPassesPgAndRejectedOnMysql(): void
    {
        $manifest = $this->parse([
            'app' => 'sand-ai',
            'version' => '1.0.0',
            'kernel_api_min' => '1.0.0',
            'databases' => ['pgsql'],
            'database_requirements' => [
                'pgsql' => ['min_version' => '15', 'extensions' => ['required' => [], 'optional' => ['pgvector']]],
            ],
        ]);

        $pgResult = PluginCompatibility::evaluate($manifest, 'pgsql', '17.0');
        self::assertTrue($pgResult['ok']);
        self::assertSame(['pgvector'], $pgResult['missing_optional_extensions']);
        self::assertNotEmpty($pgResult['warnings']);

        $mysqlResult = PluginCompatibility::evaluate($manifest, 'mysql', '8.4.3');
        self::assertFalse($mysqlResult['ok']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_DB_INCOMPATIBLE, $mysqlResult['error_code']);
    }

    public function testDatabaseVersionTooOldRejected(): void
    {
        $manifest = $this->parse([
            'app' => 'sand-probe',
            'version' => '1.0.0',
            'kernel_api_min' => '1.0.0',
            'databases' => ['pgsql', 'mysql'],
        ]);

        $oldPg = PluginCompatibility::checkDatabase($manifest, 'pgsql', '14.9');
        self::assertFalse($oldPg['ok']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_DB_INCOMPATIBLE, $oldPg['error_code']);

        $oldMysql = PluginCompatibility::checkDatabase($manifest, 'mysql', '8.0.36');
        self::assertFalse($oldMysql['ok']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_DB_INCOMPATIBLE, $oldMysql['error_code']);
    }

    public function testUnknownDatabaseVersionFailsClosed(): void
    {
        $manifest = $this->parse([
            'app' => 'sand-probe',
            'version' => '1.0.0',
            'kernel_api_min' => '1.0.0',
            'databases' => ['pgsql', 'mysql'],
        ]);

        foreach ([null, '', 'unknown'] as $version) {
            $result = PluginCompatibility::evaluate($manifest, 'pgsql', $version);

            self::assertFalse($result['ok']);
            self::assertSame(ErrorCodeRegistry::PLUGIN_DB_INCOMPATIBLE, $result['error_code']);
            self::assertStringContainsString('无法读取', implode("\n", $result['problems']));
        }
    }

    public function testSingleLowerBoundDependencyRangeAccepted(): void
    {
        $manifest = $this->parse([
            'app' => 'sand-workflow',
            'version' => '1.0.0',
            'kernel_api_min' => '1.0.0',
            'databases' => ['pgsql'],
            'requires' => ['sand-iam' => '1.0.0'],
        ]);

        self::assertTrue(PluginCompatibility::checkDependencies($manifest, ['sand-iam' => '1.9.9'])['ok']);
        self::assertFalse(PluginCompatibility::checkDependencies($manifest, ['sand-iam' => '0.9.9'])['ok']);
    }

    public function testRequiredExtensionMissingBlocksAndPresentPasses(): void
    {
        $manifest = $this->parse([
            'app' => 'sand-vec',
            'version' => '1.0.0',
            'kernel_api_min' => '1.0.0',
            'databases' => ['pgsql'],
            'database_requirements' => [
                'pgsql' => [
                    'min_version' => '15',
                    'extensions' => [
                        'required' => ['pgvector'],
                        'optional' => ['pg_trgm'],
                    ],
                ],
            ],
        ]);

        $missing = PluginCompatibility::checkDatabase($manifest, 'pgsql', '16.2', ['pg_trgm']);
        self::assertFalse($missing['ok']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_DB_EXT_MISSING, $missing['error_code']);

        $present = PluginCompatibility::checkDatabase($manifest, 'pgsql', '16.2', ['pgvector']);
        self::assertTrue($present['ok']);
        self::assertSame(['pg_trgm'], $present['missing_optional_extensions']);
    }

    public function testMigrationDeclarationMustCoverTargetDriver(): void
    {
        $manifest = $this->parse([
            'app' => 'sand-probe',
            'version' => '1.0.0',
            'kernel_api_min' => '1.0.0',
            'databases' => ['pgsql', 'mysql'],
            'migrations' => [
                'namespace' => 'sand-probe',
                'directories' => ['pgsql' => 'database/migrations/pgsql'],
            ],
        ]);

        $pg = PluginCompatibility::evaluate($manifest, 'pgsql', '15.8');
        self::assertTrue($pg['ok'], implode("\n", $pg['problems']));

        $mysql = PluginCompatibility::evaluate($manifest, 'mysql', '8.4.3');
        self::assertFalse($mysql['ok']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_DB_INCOMPATIBLE, $mysql['error_code']);
        self::assertStringContainsString('mysql', implode("\n", $mysql['problems']));
    }

    public function testDependenciesReverseDependenciesAndDowngrade(): void
    {
        $manifest = $this->parse([
            'app' => 'sand-workflow',
            'version' => '1.2.0',
            'kernel_api_min' => '1.0.0',
            'databases' => ['pgsql', 'mysql'],
            'requires' => ['sand-iam' => '1.0.0,1.5.0'],
        ]);

        $missingDep = PluginCompatibility::checkDependencies($manifest, []);
        self::assertFalse($missingDep['ok']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_DEPENDENCY_MISSING, $missingDep['error_code']);

        $badDepVer = PluginCompatibility::checkDependencies($manifest, ['sand-iam' => '1.9.0']);
        self::assertFalse($badDepVer['ok']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_VERSION_INCOMPATIBLE, $badDepVer['error_code']);

        $okDep = PluginCompatibility::checkDependencies($manifest, ['sand-iam' => '1.2.0']);
        self::assertTrue($okDep['ok']);

        $reverseBlocked = PluginCompatibility::checkReverseDependencies('sand-iam', [
            'sand-workflow' => ['sand-iam' => '1.0.0,1.5.0'],
            'sand-other' => [],
        ]);
        self::assertFalse($reverseBlocked['ok']);
        self::assertSame(['sand-workflow'], $reverseBlocked['dependents']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_DEPENDENCY_BLOCKED, $reverseBlocked['error_code']);

        $downgrade = PluginCompatibility::checkUpgrade($manifest, '1.3.0');
        self::assertFalse($downgrade['ok']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_DOWNGRADE_FORBIDDEN, $downgrade['error_code']);

        $breaksDependent = PluginCompatibility::checkUpgrade(
            $this->parse([
                'app' => 'sand-iam',
                'version' => '2.0.0',
                'kernel_api_min' => '1.0.0',
                'databases' => ['pgsql'],
            ]),
            '1.2.0',
            ['sand-workflow' => ['sand-iam' => '1.0.0,1.5.0']],
        );
        self::assertFalse($breaksDependent['ok']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_DEPENDENCY_BLOCKED, $breaksDependent['error_code']);
    }

    public function testDependencyCycleRejectedOnUpgrade(): void
    {
        $manifest = $this->parse([
            'app' => 'sand-a',
            'version' => '1.1.0',
            'kernel_api_min' => '1.0.0',
            'databases' => ['pgsql'],
            'requires' => ['sand-b' => '1.0.0'],
        ]);

        $result = PluginCompatibility::checkUpgrade($manifest, '1.0.0', [
            'sand-a' => [],
            'sand-b' => ['sand-c' => '1.0.0'],
            'sand-c' => ['sand-a' => '1.0.0'],
        ]);

        self::assertFalse($result['ok']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_DEPENDENCY_BLOCKED, $result['error_code']);
        self::assertStringContainsString('sand-a -> sand-b -> sand-c -> sand-a', implode("\n", $result['problems']));
    }

    public function testCrossPluginPrefixCollisionAndContainmentBlocked(): void
    {
        $containment = PluginNamingGuard::checkCrossPluginConflicts('sand-ai-ext', ['sand-ai']);
        self::assertFalse($containment['ok']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION, $containment['error_code']);

        $compactCollision = PluginNamingGuard::checkCrossPluginConflicts('sand-a-i', ['sand-ai']);
        self::assertFalse($compactCollision['ok']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION, $compactCollision['error_code']);

        $clean = PluginNamingGuard::checkCrossPluginConflicts('sand-workflow', ['sand-ai', 'sand-probe']);
        self::assertTrue($clean['ok']);
    }

    public function testSupplyChainSbomAndLockfileValidation(): void
    {
        $badSbom = PackageSupplyChain::validateSbom(json_encode([
            'bomFormat' => 'CycloneDX',
            'specVersion' => '1.4',
            'version' => 1,
            'metadata' => ['component' => ['name' => 'sand-ai']],
            'components' => [],
        ], JSON_THROW_ON_ERROR));
        self::assertFalse($badSbom['ok']);

        $goodSbom = PackageSupplyChain::validateSbom(json_encode([
            'bomFormat' => 'CycloneDX',
            'specVersion' => '1.5',
            'version' => 1,
            'metadata' => ['component' => ['name' => 'sand-ai']],
            'components' => [['type' => 'library', 'name' => 'psr/log']],
        ], JSON_THROW_ON_ERROR));
        self::assertTrue($goodSbom['ok']);
        self::assertSame(1, $goodSbom['component_count']);

        $badLock = PackageSupplyChain::validateComposerLock('{"packages":[]}');
        self::assertFalse($badLock['ok']);

        $goodLock = PackageSupplyChain::validateComposerLock(json_encode([
            'content-hash' => str_repeat('f', 32),
            'packages' => [['name' => 'psr/log', 'version' => '3.0.0']],
            'packages-dev' => [],
        ], JSON_THROW_ON_ERROR));
        self::assertTrue($goodLock['ok']);
        self::assertSame(1, $goodLock['package_count']);
    }

    /** @param array<string, mixed> $payload */
    private function parse(array $payload): PluginPackageManifest
    {
        $parsed = PluginPackageManifest::parse(json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertSame([], $parsed['problems'], implode("\n", $parsed['problems']));
        $manifest = $parsed['manifest'];
        self::assertNotNull($manifest);

        return $manifest;
    }
}
