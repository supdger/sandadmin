<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Id;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Id\LegacyIdPolicy;
use Sandadmin\Infra\Id\SnowflakeConfigException;
use Sandadmin\Infra\Id\SnowflakeGenerator;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Task\SystemClock;

final class LegacyIdPolicyTest extends TestCase
{
    private const EVIDENCE = 'target=test-db-sha256;recovery=test-recovery-ref;approval=test-approval-ref';

    public function testRejectsUnverifiedFloorAndTaskActivation(): void
    {
        $this->assertConfigRejected(['mode' => 'leased', 'evidence' => self::EVIDENCE]);
        $this->assertConfigRejected(['mode' => 'leased', 'floor' => '0', 'evidence' => self::EVIDENCE]);
        $this->assertConfigRejected(['mode' => 'leased', 'floor' => 'abc', 'evidence' => self::EVIDENCE]);
        $this->assertConfigRejected(['mode' => 'leased', 'floor' => '1']);
        $this->assertConfigRejected(['mode' => 'leased', 'floor' => '1', 'evidence' => 'target=only']);
        $this->assertConfigRejected([
            'mode' => 'leased',
            'floor' => '1',
            'evidence' => self::EVIDENCE,
            'task_run_activation' => '1',
        ]);
        $this->assertConfigRejected([
            'mode' => 'leased',
            'floor' => '1',
            'evidence' => self::EVIDENCE,
            'tables' => 'sand_system_file,sand_system_task_run',
        ]);
        $this->assertConfigRejected([
            'mode' => 'leased',
            'floor' => '1',
            'evidence' => self::EVIDENCE,
            'tables' => 'sand_system_file',
        ]);

        $policy = LegacyIdPolicy::fromArray([
            'mode' => 'leased',
            'floor' => '1',
            'evidence' => self::EVIDENCE,
        ]);
        self::assertTrue($policy->isLeased());
        self::assertSame(self::EVIDENCE, $policy->evidenceReference());
        self::assertTrue($policy->useExplicitId(
            LegacyIdPolicy::TABLE_FILE,
            'Sandadmin\\Infra\\File\\PdoFileRepository::insert',
        ));
        self::assertFalse($policy->useExplicitId(
            LegacyIdPolicy::TABLE_TASK_RUN,
            'Sandadmin\\Task\\PdoTaskStore::insert',
            true,
        ));
        self::assertTrue($policy->useExplicitId(
            LegacyIdPolicy::TABLE_TASK_RUN,
            LegacyIdPolicy::WRITER_USER_EXPORT_TASK,
            true,
        ));
        self::assertFalse($policy->useExplicitId(
            LegacyIdPolicy::TABLE_TASK_RUN,
            LegacyIdPolicy::WRITER_USER_EXPORT_TASK,
            false,
        ));

        $compat = LegacyIdPolicy::fromArray(['mode' => 'compat']);
        self::assertFalse($compat->useExplicitId(
            LegacyIdPolicy::TABLE_FILE,
            'Sandadmin\\Infra\\File\\PdoFileRepository::insert',
        ));
        $this->expectException(\RuntimeException::class);
        $compat->useExplicitId(LegacyIdPolicy::TABLE_FILE, 'Sandadmin\\Module\\Unknown::write');
    }

    public function testNoAutomaticNodeAcquisition(): void
    {
        $hadMounted = true;
        try {
            $mounted = SnowflakeRuntime::generator();
        } catch (SnowflakeConfigException) {
            $hadMounted = false;
            $mounted = new SnowflakeGenerator(1023, new SystemClock(), 10);
        }
        SnowflakeRuntime::reset();
        try {
            $policy = LegacyIdPolicy::fromArray([
                'mode' => 'leased',
                'floor' => '1',
                'evidence' => self::EVIDENCE,
            ]);
            try {
                $policy->nextFor(LegacyIdPolicy::TABLE_FILE);
                self::fail('未挂载发号器时不得自动取节点');
            } catch (SnowflakeConfigException) {
                $this->addToAssertionCount(1);
            }

            SnowflakeRuntime::mount($mounted);
            $id = $policy->nextFor(LegacyIdPolicy::TABLE_FILE);
            self::assertGreaterThan(1, $id);

            $highFloor = LegacyIdPolicy::fromArray([
                'mode' => 'leased',
                'floor' => (string) PHP_INT_MAX,
                'evidence' => self::EVIDENCE,
            ]);
            $this->expectException(\RuntimeException::class);
            $highFloor->nextFor(LegacyIdPolicy::TABLE_FILE);
        } finally {
            SnowflakeRuntime::reset();
            if ($hadMounted) {
                SnowflakeRuntime::mount($mounted);
            }
        }
    }

    public function testCompatTaskMatrixKeepsExistingWriterSplit(): void
    {
        $policy = LegacyIdPolicy::fromArray(['mode' => 'compat']);
        self::assertTrue($policy->useExplicitId(
            LegacyIdPolicy::TABLE_TASK_RUN,
            LegacyIdPolicy::WRITER_USER_EXPORT_TASK,
            true,
        ));
        self::assertFalse($policy->useExplicitId(
            LegacyIdPolicy::TABLE_TASK_RUN,
            'Sandadmin\\Infra\\File\\PdoCleanupQueue::enqueue',
            true,
        ));
        self::assertFalse($policy->useExplicitId(
            LegacyIdPolicy::TABLE_TASK_RUN,
            'Sandadmin\\Task\\PdoTaskStore::insert',
            true,
        ));
    }

    /** @param array<string, mixed> $config */
    private function assertConfigRejected(array $config): void
    {
        try {
            LegacyIdPolicy::fromArray($config);
        } catch (SnowflakeConfigException) {
            $this->addToAssertionCount(1);

            return;
        }
        self::fail('配置应被拒绝：' . json_encode($config, JSON_UNESCAPED_UNICODE));
    }
}
