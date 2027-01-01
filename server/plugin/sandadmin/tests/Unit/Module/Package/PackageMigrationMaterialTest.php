<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Package\PackageMigrationMaterial;
use Sandadmin\Module\Package\PluginPackageManifest;
use Sandadmin\Tests\Support\PackageKit;

/** 迁移恢复材料的重建核验：验包结论必须在恢复时原样重建。 */
final class PackageMigrationMaterialTest extends TestCase
{
    /** 回归：验包允许一个方言目录嵌套在另一个方言目录下（两边都已声明），
     * 恢复重建核验不得再把子目录的文件当成父目录的非法嵌套拒绝。 */
    public function testNestedDialectDirectoriesPassVerification(): void
    {
        $manifestJson = json_encode([
            'app' => 'sand-dual',
            'version' => '1.0.0',
            'kernel_api_min' => '1.0.0',
            'databases' => ['pgsql', 'mysql'],
            'migrations' => [
                'namespace' => 'sand-dual',
                'directories' => [
                    'pgsql' => 'database/migrations',
                    'mysql' => 'database/migrations/mysql',
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $manifest = PluginPackageManifest::parse($manifestJson)['manifest'];
        self::assertNotNull($manifest);

        $pgSql = 'CREATE TABLE sand_dual_item (id BIGINT PRIMARY KEY);';
        $mySql = 'CREATE TABLE sand_dual_item (id BIGINT PRIMARY KEY) ENGINE=InnoDB;';
        $pgContract = PackageKit::migrationSchemaContract(
            'sand-dual',
            'pgsql',
            ['0001_init.sql' => $pgSql],
            ['table:public.sand_dual_item'],
        );
        $myContract = PackageKit::migrationSchemaContract(
            'sand-dual',
            'mysql',
            ['0001_init.sql' => $mySql],
            ['table:mysql.sand_dual_item'],
        );

        $materials = [];
        foreach ([
            'database/migrations/schema-contract.json' => $pgContract,
            'database/migrations/0001_init.sql' => $pgSql,
            'database/migrations/mysql/schema-contract.json' => $myContract,
            'database/migrations/mysql/0001_init.sql' => $mySql,
        ] as $path => $bytes) {
            $materials[$path] = base64_encode($bytes);
        }

        PackageMigrationMaterial::assertVerified($manifest, $materials);

        self::assertSame(['0001'], PackageMigrationMaterial::migrationVersions($materials));
    }
}
