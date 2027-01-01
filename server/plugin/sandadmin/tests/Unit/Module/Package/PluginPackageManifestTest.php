<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Package\PluginPackageManifest;
use Sandadmin\Tests\Support\PackageKit;

/** manifest.json 的逐字段校验：问题攒清单不抛异常，有问题就不给 manifest。 */
final class PluginPackageManifestTest extends TestCase
{
    public function testFixtureManifestParses(): void
    {
        $raw = file_get_contents(PackageKit::fixtureDir('sand-hello') . '/manifest.json');
        self::assertIsString($raw);
        $parsed = PluginPackageManifest::parse($raw);

        self::assertSame([], $parsed['problems']);
        $manifest = $parsed['manifest'];
        self::assertNotNull($manifest);
        self::assertSame('sand-hello', $manifest->app);
        self::assertSame('0.1.0', $manifest->version);
        self::assertSame('1.0.0', $manifest->kernelApiMin);
        self::assertSame('1.9.9', $manifest->kernelApiMax);
        self::assertSame(['pgsql', 'mysql'], $manifest->databases);
        self::assertSame([], $manifest->requires);
    }

    public function testInvalidJsonReportsProblem(): void
    {
        $parsed = PluginPackageManifest::parse('{broken');

        self::assertNull($parsed['manifest']);
        self::assertNotEmpty($parsed['problems']);
    }

    public function testBadAppReportsProblem(): void
    {
        $parsed = PluginPackageManifest::parse($this->manifest(['app' => 'Sand_Hello']));

        self::assertNull($parsed['manifest']);
        self::assertNotEmpty($parsed['problems']);
    }

    public function testMissingKernelMinReportsProblem(): void
    {
        $parsed = PluginPackageManifest::parse('{"app": "sand-hello", "version": "0.1.0", "databases": ["pgsql"]}');

        self::assertNull($parsed['manifest']);
        $text = implode("\n", $parsed['problems']);
        self::assertStringContainsString('kernel_api_min', $text);
    }

    public function testOmittingKernelMaxAllowsSameMajorForwardCompatibility(): void
    {
        $parsed = PluginPackageManifest::parse(json_encode([
            'app' => 'sand-hello',
            'version' => '1.0.0',
            'kernel_api_min' => '1.0.0',
            'databases' => ['pgsql', 'mysql'],
        ], JSON_THROW_ON_ERROR));

        self::assertSame([], $parsed['problems']);
        $manifest = $parsed['manifest'];
        self::assertNotNull($manifest);
        self::assertNull($manifest->declaredApiMax);
        self::assertSame('1.0.0', $manifest->kernelApiMin);
        self::assertSame('1.999999.999999', $manifest->kernelApiMax);
    }

    public function testReservedAppRejectedWithNamespaceReservedCode(): void
    {
        foreach (['system', 'host', 'sandadmin', 'core', 'kernel', 'sand-system'] as $reserved) {
            $parsed = PluginPackageManifest::parse($this->manifest(['app' => $reserved]));
            self::assertNull($parsed['manifest'], '保留词应被拒绝：' . $reserved);
            self::assertSame(\Sandadmin\Contract\Generated\ErrorCodeRegistry::PLUGIN_NAMESPACE_RESERVED, $parsed['error_code']);
        }
    }

    public function testDatabaseRequirementsAndExtensionsParse(): void
    {
        $parsed = PluginPackageManifest::parse($this->manifest([
            'app' => 'sand-ai',
            'namespace' => 'plugin\\sandai\\src\\',
            'table_prefix' => 'sand_ai_',
            'databases' => ['pgsql'],
            'database_requirements' => [
                'pgsql' => [
                    'min_version' => '15',
                    'extensions' => [
                        'required' => ['pg_trgm'],
                        'optional' => ['pgvector'],
                    ],
                ],
            ],
        ]));

        self::assertSame([], $parsed['problems']);
        $manifest = $parsed['manifest'];
        self::assertNotNull($manifest);
        $pg = $manifest->requirementFor('pgsql');
        self::assertNotNull($pg);
        self::assertSame('15', $pg->minVersion);
        self::assertSame(['pg_trgm'], $pg->requiredExtensions);
        self::assertSame(['pgvector'], $pg->optionalExtensions);
        self::assertNull($manifest->requirementFor('mysql'));
    }

    public function testDatabaseRequirementBelowHostFloorRejected(): void
    {
        $parsed = PluginPackageManifest::parse($this->manifest([
            'databases' => ['mysql'],
            'database_requirements' => [
                'mysql' => ['min_version' => '8.0'],
            ],
        ]));

        self::assertNull($parsed['manifest']);
        self::assertSame(\Sandadmin\Contract\Generated\ErrorCodeRegistry::PLUGIN_DB_INCOMPATIBLE, $parsed['error_code']);
    }

    public function testNamespaceMayOmitTrailingBackslashLikeScaffoldOutput(): void
    {
        $parsed = PluginPackageManifest::parse($this->manifest([
            'app' => 'sand-probe',
            'namespace' => 'plugin\\sandprobe\\src',
            'table_prefix' => 'sand_probe_',
        ]));

        self::assertSame([], $parsed['problems']);
        self::assertNotNull($parsed['manifest']);
        self::assertSame('plugin\\sandprobe\\src', $parsed['manifest']->phpNamespace);
    }

    public function testBareSlugUsesSandTablePrefix(): void
    {
        $parsed = PluginPackageManifest::parse($this->manifest([
            'app' => 'inventory',
            'namespace' => 'plugin\inventory\src',
            'table_prefix' => 'sand_inventory_',
        ]));

        self::assertSame([], $parsed['problems']);
        self::assertNotNull($parsed['manifest']);
        self::assertSame('sand_inventory_', $parsed['manifest']->tablePrefix);
    }

    public function testNamespaceAndTablePrefixEnforced(): void
    {
        $valid = PluginPackageManifest::parse($this->manifest([
            'app' => 'sand-probe',
            'namespace' => 'plugin\\sandprobe\\src\\',
            'source_dir' => 'src',
            'table_prefix' => 'sand_probe_',
        ]));
        self::assertSame([], $valid['problems']);
        self::assertNotNull($valid['manifest']);
        self::assertSame('plugin\\sandprobe\\src\\', $valid['manifest']->phpNamespace);
        self::assertSame('sand_probe_', $valid['manifest']->tablePrefix);

        $reservedNs = PluginPackageManifest::parse($this->manifest([
            'app' => 'sand-probe',
            'namespace' => 'Sandadmin\\Module\\Evil\\',
        ]));
        self::assertNull($reservedNs['manifest']);
        self::assertSame(\Sandadmin\Contract\Generated\ErrorCodeRegistry::PLUGIN_NAMESPACE_RESERVED, $reservedNs['error_code']);

        $forgedPrefix = PluginPackageManifest::parse($this->manifest([
            'app' => 'sand-probe',
            'table_prefix' => 'sand_other_',
        ]));
        self::assertNull($forgedPrefix['manifest']);
        self::assertSame(\Sandadmin\Contract\Generated\ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION, $forgedPrefix['error_code']);

        $reservedPrefix = PluginPackageManifest::parse($this->manifest([
            'app' => 'sand-probe',
            'namespace' => 'plugin\\sandprobe\\src\\',
            'table_prefix' => 'sand_system_',
        ]));
        self::assertNull($reservedPrefix['manifest']);
        self::assertSame(\Sandadmin\Contract\Generated\ErrorCodeRegistry::PLUGIN_NAMESPACE_RESERVED, $reservedPrefix['error_code']);
    }

    public function testStructuredMigrationsParseAndRejectForgedNamespace(): void
    {
        $valid = PluginPackageManifest::parse($this->manifest([
            'app' => 'sand-probe',
            'namespace' => 'plugin\\sandprobe\\src\\',
            'table_prefix' => 'sand_probe_',
            'databases' => ['pgsql', 'mysql'],
            'migrations' => [
                'namespace' => 'sand-probe',
                'directories' => [
                    'pgsql' => 'database/migrations',
                    'mysql' => 'database/migrations/mysql',
                ],
            ],
        ]));
        self::assertSame([], $valid['problems']);
        self::assertNotNull($valid['manifest']);
        self::assertNotNull($valid['manifest']->migrations);
        self::assertSame('sand-probe', $valid['manifest']->migrations->namespace);
        self::assertSame([
            'pgsql' => 'database/migrations',
            'mysql' => 'database/migrations/mysql',
        ], $valid['manifest']->migrations->directories);

        $forged = PluginPackageManifest::parse($this->manifest([
            'app' => 'sand-probe',
            'migrations' => [
                'namespace' => 'host',
                'directories' => ['pgsql' => 'database/migrations'],
            ],
        ]));
        self::assertNull($forged['manifest']);
        self::assertSame(\Sandadmin\Contract\Generated\ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION, $forged['error_code']);
    }

    public function testEmptyRequiresObjectAndSelfDependencyRejected(): void
    {
        $emptyRequires = PluginPackageManifest::parse($this->manifest(['requires' => []]));
        self::assertNull($emptyRequires['manifest']);

        $selfDep = PluginPackageManifest::parse($this->manifest([
            'app' => 'sand-hello',
            'requires' => ['sand-hello' => '1.0.0'],
        ]));
        self::assertNull($selfDep['manifest']);
    }

    public function testCrossMajorRangeReportsProblem(): void
    {
        $parsed = PluginPackageManifest::parse($this->manifest([
            'kernel_api_min' => '1.0.0',
            'kernel_api_max' => '2.0.0',
        ]));

        self::assertNull($parsed['manifest']);
        self::assertNotEmpty($parsed['problems']);
    }

    public function testInvertedRangeReportsProblem(): void
    {
        $parsed = PluginPackageManifest::parse($this->manifest([
            'kernel_api_min' => '1.9.9',
            'kernel_api_max' => '1.0.0',
        ]));

        self::assertNull($parsed['manifest']);
        self::assertNotEmpty($parsed['problems']);
    }

    public function testEmptyDatabasesReportsProblem(): void
    {
        $parsed = PluginPackageManifest::parse($this->manifest(['databases' => []]));

        self::assertNull($parsed['manifest']);
        self::assertNotEmpty($parsed['problems']);
    }

    public function testUnknownDatabaseReportsProblem(): void
    {
        $parsed = PluginPackageManifest::parse($this->manifest(['databases' => ['sqlite']]));

        self::assertNull($parsed['manifest']);
        self::assertNotEmpty($parsed['problems']);
    }

    public function testValidRequiresParses(): void
    {
        $parsed = PluginPackageManifest::parse($this->manifest([
            'requires' => ['sand-iam' => '0.8.0,0.9.9'],
        ]));

        self::assertSame([], $parsed['problems']);
        self::assertSame(['sand-iam' => '0.8.0,0.9.9'], $parsed['manifest']?->requires);
    }

    public function testBadRequiresRangeReportsProblem(): void
    {
        $parsed = PluginPackageManifest::parse($this->manifest([
            'requires' => ['sand-iam' => 'not-a-range'],
        ]));

        self::assertNull($parsed['manifest']);
        self::assertNotEmpty($parsed['problems']);
    }

    /** @param array<string, mixed> $overrides */
    private function manifest(array $overrides): string
    {
        return PackageKit::fixtureManifest('sand-hello', $overrides);
    }
}
