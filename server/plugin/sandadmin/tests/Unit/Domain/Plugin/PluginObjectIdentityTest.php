<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Plugin;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Plugin\PluginObjectIdentity;

final class PluginObjectIdentityTest extends TestCase
{
    public function testAcceptsCanonicalIdentity(): void
    {
        $identity = PluginObjectIdentity::create('db-1', 'public', 'table', 'sand_demo_item');

        self::assertSame('db-1', $identity->databaseIdentity);
        self::assertSame('sand_demo_item', $identity->objectName);
    }

    public function testRejectsTrailingSpaceInEveryIdentityPart(): void
    {
        foreach (['database', 'schema', 'type', 'name'] as $part) {
            $values = [
                'database' => 'db-1',
                'schema' => 'public',
                'type' => 'table',
                'name' => 'sand_demo_item',
            ];
            $values[$part] .= ' ';
            try {
                PluginObjectIdentity::create($values['database'], $values['schema'], $values['type'], $values['name']);
                self::fail("{$part} 尾空格必须被拒绝");
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('禁止尾空格', $exception->getMessage());
            }
        }
    }

    public function testRejectsEmptyAndOverlongIdentity(): void
    {
        $limits = ['database' => 128, 'schema' => 64, 'type' => 24, 'name' => 128];
        foreach ($limits as $part => $limit) {
            foreach (['', str_repeat('x', $limit + 1)] as $badValue) {
                $values = [
                    'database' => 'db-1',
                    'schema' => 'public',
                    'type' => 'table',
                    'name' => 'sand_demo_item',
                ];
                $values[$part] = $badValue;
                try {
                    PluginObjectIdentity::create($values['database'], $values['schema'], $values['type'], $values['name']);
                    self::fail("{$part} 空值或超长必须被拒绝");
                } catch (\InvalidArgumentException $exception) {
                    self::assertStringContainsString('长度必须', $exception->getMessage());
                }
            }
        }
    }
}
