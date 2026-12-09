<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Db;

use PHPUnit\Framework\TestCase;

/** 授权主从夹具入口；无独立主从环境时明确跳过，不用单库伪装复制证据。 */
final class ReplicaRoutingTest extends TestCase
{
    protected function setUp(): void
    {
        $primary = getenv('SAND_TEST_DB_URL');
        $replica = getenv('SAND_TEST_REPLICA_DB_URL');
        if (!is_string($primary) || $primary === '' || !is_string($replica) || $replica === '') {
            self::markTestSkipped('需要授权的一主一从临时库与故障夹具');
        }
    }

    public function testDictionaryReadsReplicaAfterPrimaryAuthorization(): void
    {
        self::markTestIncomplete('授权主从夹具尚未提供：需分别记录权限 SQL 与展示 SQL 的实际连接角色');
    }

    public function testStickySurvivesInstanceAndRedisLoss(): void
    {
        self::markTestIncomplete('授权双实例与 Redis 故障夹具尚未提供');
    }

    public function testReplicaStopAndRejoin(): void
    {
        self::markTestIncomplete('授权停复制、暂停重放、错源与代次故障夹具尚未提供');
    }
}
