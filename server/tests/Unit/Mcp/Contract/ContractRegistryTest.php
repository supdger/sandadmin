<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\Tests\Unit\Mcp\Contract;

use app\Mcp\Contract\ContractRegistry;
use app\Mcp\Contract\ModuleBlueprint;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ContractRegistryTest extends TestCase
{
    public function testProductionContractsAreAnExplicitSubsetOfDevelopmentMetadata(): void
    {
        $production = ModuleBlueprint::fromArray(self::minimalBlueprint('production_module', true));
        $development = ModuleBlueprint::fromArray(self::minimalBlueprint('development_module', false));
        $registry = new ContractRegistry([$production, $development]);

        self::assertSame(['production_module', 'development_module'], array_keys($registry->developmentContracts()));
        self::assertSame(['production_module'], array_keys($registry->productionContracts()));
        self::assertSame($production, $registry->productionContract('production_module'));
        self::assertNull($registry->productionContract('development_module'));
        self::assertNull($registry->productionContract('missing_module'));
    }

    public function testRegistryRejectsDuplicateModuleId(): void
    {
        $contract = ModuleBlueprint::fromArray(self::minimalBlueprint('duplicate_module', true));

        $this->expectException(InvalidArgumentException::class);
        new ContractRegistry([$contract, $contract]);
    }

    /** @return array<string, mixed> */
    private static function minimalBlueprint(string $moduleId, bool $productionEnabled): array
    {
        return [
            'module_id' => $moduleId,
            'schema_version' => '1.0.0',
            'name' => $moduleId,
            'permissions_prefix' => 'asset:' . $moduleId,
            'menu_path' => '/asset/' . str_replace('_', '-', $moduleId),
            'tables' => [
                'postgresql' => 'sand_' . $moduleId,
                'mysql' => 'sand_' . $moduleId,
            ],
            'primary_key' => [
                'column' => 'id',
                'strategy' => 'snowflake_bigint',
            ],
            'fields' => [
                [
                    'field_id' => 'fld_' . $moduleId . '_id',
                    'name' => 'id',
                    'type' => 'bigint',
                ],
            ],
            'tombstones' => [],
            'fixed_metrics' => [],
            'write_tier' => 'read_only',
            'production_enabled' => $productionEnabled,
        ];
    }
}
