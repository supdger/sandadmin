<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Tenancy;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Tenancy\OrgTableCatalog;

final class OrgTableCatalogTest extends TestCase
{
    public function testTablesInFindsOnlyTablesWithOrgIdBeforeStatementEnd(): void
    {
        $sql = <<<'SQL'
CREATE TABLE sand_org_user (
    id bigint PRIMARY KEY,
    org_id bigint NOT NULL,
    name varchar(64) NOT NULL
);
CREATE TABLE sand_system_role (
    id bigint PRIMARY KEY,
    name varchar(64) NOT NULL
);
INSERT INTO sand_system_role (name) VALUES ('org_id in text is not a column');
SQL;

        self::assertSame(['sand_org_user'], OrgTableCatalog::tablesIn($sql));
    }

    public function testFromMigrationsReadsSqlFilesAndSkipsDownScripts(): void
    {
        $root = sys_get_temp_dir() . '/org-catalog-' . bin2hex(random_bytes(6));
        if (!mkdir($root) && !is_dir($root)) {
            self::fail('无法创建测试目录');
        }
        try {
            file_put_contents($root . '/0001_create_org_user.sql', "CREATE TABLE sand_org_user (id bigint, org_id bigint);\n");
            file_put_contents($root . '/0001_create_org_user.down.sql', "CREATE TABLE sand_wrong (id bigint, org_id bigint);\n");
            file_put_contents($root . '/0002_create_role.sql', "CREATE TABLE sand_system_role (id bigint);\n");
            mkdir($root . '/mysql');
            file_put_contents($root . '/mysql/0003_create_org_post.sql', "CREATE TABLE sand_org_post (id bigint, org_id bigint);\n");

            self::assertSame(['sand_org_post', 'sand_org_user'], OrgTableCatalog::fromMigrations($root));
        } finally {
            foreach (glob($root . '/mysql/*.sql') ?: [] as $file) {
                unlink($file);
            }
            if (is_dir($root . '/mysql')) {
                rmdir($root . '/mysql');
            }
            foreach (glob($root . '/*.sql') ?: [] as $file) {
                unlink($file);
            }
            rmdir($root);
        }
    }
}
