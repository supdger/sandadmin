<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Plugin;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleEvent;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleException;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleOperation;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleState;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Plugin\Lifecycle\DbalStateStore;
use Sandadmin\Module\Package\Lifecycle\EmptyLifecycleOperation;
use Sandadmin\Module\Package\Lifecycle\PluginHookDispatcher;
use Sandadmin\Module\Package\Lifecycle\PluginLifecycleService;

/**
 * 生命周期 DBAL 账本：跨进程锁、五态落库、组织隔离与升级失败恢复。
 * 需要 SAND_TEST_DB_URL 指向已应用 0018 迁移的 PostgreSQL/MySQL 测试库。
 */
final class DbalStateStoreTest extends TestCase
{
    private const APP = 'sand-lifecycle-test';

    private Connection $conn;
    private DbalStateStore $store;

    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_TEST_DB_URL 指向已迁移测试库');
        }
        $this->conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        $this->store = new DbalStateStore($this->conn);
        $this->wipe();
    }

    protected function tearDown(): void
    {
        if (isset($this->conn)) {
            $this->wipe();
            $this->conn->close();
        }
    }

    public function testLifecyclePersistsAndIsolatesByOrganization(): void
    {
        $service = $this->service();

        $service->install('org-one', self::APP, '1.0.0', new EmptyLifecycleOperation());
        $service->enable('org-one', self::APP);
        $service->disable('org-one', self::APP);
        $service->upgrade('org-one', self::APP, '1.1.0', new EmptyLifecycleOperation());

        $record = $service->record('org-one', self::APP);
        self::assertSame(PluginLifecycleState::Disabled, $record->state);
        self::assertSame('1.1.0', $record->version);
        self::assertSame(PluginLifecycleState::Uninstalled, $service->record('org-two', self::APP)->state);

        $service->uninstall('org-one', self::APP);
        self::assertSame(PluginLifecycleState::Uninstalled, $service->record('org-one', self::APP)->state);
    }

    public function testLegacyHyphenPluginIdPersists(): void
    {
        $service = $this->service();
        $service->install('org-one', 'hello-tools', '1.0.0', new EmptyLifecycleOperation());

        $record = $service->record('org-one', 'hello-tools');
        self::assertSame(PluginLifecycleState::Installed, $record->state);
        self::assertSame('1.0.0', $record->version);
    }

    public function testUpgradeFailureRestoresPersistedRecord(): void
    {
        $service = $this->service();
        $service->install('org-one', self::APP, '1.0.0', new EmptyLifecycleOperation());
        $service->enable('org-one', self::APP);

        try {
            $service->upgrade('org-one', self::APP, '1.1.0', new FailingLifecycleOperation());
            self::fail('升级失败没有抛出生命周期异常');
        } catch (PluginLifecycleException) {
            $record = $service->record('org-one', self::APP);
            self::assertSame(PluginLifecycleState::Enabled, $record->state);
            self::assertSame('1.0.0', $record->version);
        }
    }

    public function testLifecycleLockAcquiresAndReleases(): void
    {
        $this->store->acquire('org-one', self::APP);
        $this->store->release('org-one', self::APP);
        $this->store->acquire('org-one', self::APP);
        $this->store->release('org-one', self::APP);

        self::assertNull($this->store->find('org-one', self::APP));
    }

    public function testLifecycleLockExcludesSecondConnection(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $second = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        try {
            $other = new DbalStateStore($second);
            $this->store->acquire('org-one', self::APP);
            $failure = null;
            try {
                try {
                    $other->acquire('org-one', self::APP);
                } catch (PluginLifecycleException $error) {
                    $failure = $error;
                }
            } finally {
                $this->store->release('org-one', self::APP);
            }
            self::assertInstanceOf(PluginLifecycleException::class, $failure);

            $other->acquire('org-one', self::APP);
            $other->release('org-one', self::APP);
        } finally {
            $second->close();
        }
    }

    private function service(): PluginLifecycleService
    {
        return new PluginLifecycleService($this->store, new PluginHookDispatcher());
    }

    private function wipe(): void
    {
        $this->conn->executeStatement(
            'DELETE FROM sand_system_plugin_lifecycle WHERE plugin_code IN (?, ?)',
            [self::APP, 'hello-tools'],
        );
    }
}

final class FailingLifecycleOperation implements PluginLifecycleOperation
{
    public function run(PluginLifecycleEvent $event): void
    {
        throw new \RuntimeException('upgrade failed');
    }

    public function rollback(PluginLifecycleEvent $event, \Throwable $failure): void
    {
    }

    public function commit(PluginLifecycleEvent $event): void
    {
    }
}
