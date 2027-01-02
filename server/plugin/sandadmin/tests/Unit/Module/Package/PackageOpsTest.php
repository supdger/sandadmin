<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\Plugin\PluginManifestLoader;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Infra\RuntimeAssembly;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Package\PackageOps;
use Sandadmin\Module\Package\PluginRuntimeState;
use Sandadmin\Tests\Support\Disconnected;
use Sandadmin\Tests\Support\FakeRuntimeProbe;
use Sandadmin\Tests\Support\PluginLedgerSchema;

/**
 * 插件与系统升级网页入口。写操作必须在第一次查询前拒绝，用免构造实例证明（触达连接即 Error）；
 * 列表与运行清单在内存 sqlite 账本上核对，双库行为见 Integration 同名测试。
 */
final class PackageOpsTest extends TestCase
{
    private OrgActor $super;
    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        foreach (['SAND_PACKAGE_OPS'] as $name) {
            $this->envBackup[$name] = getenv($name);
        }
        $this->super = new OrgActor(7, '超管', null, true, ['*']);
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
    }

    private function opsOn(): void
    {
        putenv('SAND_PACKAGE_OPS=1');
    }

    private function opsOff(): void
    {
        putenv('SAND_PACKAGE_OPS');
    }

    private function ops(): PackageOps
    {
        return Disconnected::make(PackageOps::class);
    }

    public function testOverviewShape(): void
    {
        $this->opsOn();
        $result = $this->ops()->overview('req-1');

        self::assertSame(200, $result['status']);
        self::assertSame([
            'compiled' => false,
            'package_ops_enabled' => false,
            'signature_required' => true,
        ], $result['body']['data']);
    }

    public function testListsFollowLedgerRegardlessOfSwitch(): void
    {
        $ops = new PackageOps($this->ledger(), $this->manifests());
        foreach ([$this->opsOn(...), $this->opsOff(...)] as $switch) {
            $switch();
            self::assertSame(['sand-gone', 'sand-hello', 'sand-off'], array_column($this->items($ops->market('req-2')), 'code'));
            self::assertSame(['sand-hello', 'sand-off'], array_column($this->items($ops->installed('req-2')), 'code'));
        }

        [$hello, $off] = $this->items($ops->installed('req-2'));
        self::assertSame('enabled', $hello['state'], '库里的 installed 是启用态的旧写法');
        self::assertTrue($hello['signature_verified']);
        self::assertSame('running', $hello['task_state']);
        self::assertFalse($hello['upgrade_available']);
        self::assertSame(['menus' => [
            ['title' => '你好示例', 'url' => '/plugin/sand-hello'],
            ['title' => '关于', 'url' => '/plugin/sand-hello/more/about'],
        ]], $hello['provides']);

        self::assertFalse($off['signature_verified'], '没登记签名人就不能显示已验签');
        self::assertNull($off['task_state']);
        self::assertSame(['menus' => [['title' => '停用插件', 'url' => '/plugin/sand-off']]], $off['provides']);
    }

    public function testShowPluginReadsLedgerRow(): void
    {
        $ops = new PackageOps($this->ledger(), $this->manifests());
        $found = $ops->showPlugin('sand-hello', 'req-2');

        self::assertSame(200, $found['status']);
        $data = $found['body']['data'] ?? null;
        self::assertIsArray($data);
        self::assertSame('0.1.0', $data['version']);
        self::assertSame(404, $ops->showPlugin('flow', 'req-2')['status'], '账本没有的插件不能凭空出现');
    }

    public function testRuntimeManifestListsEnabledPlugins(): void
    {
        $connection = $this->ledger();
        $ops = new PackageOps($connection, $this->manifests());

        $data = $this->runtime($ops, PluginRuntimeState::Ready);
        self::assertIsString($data['generated_time']);
        self::assertNotFalse(\DateTimeImmutable::createFromFormat(DATE_ATOM, $data['generated_time']));
        unset($data['generated_time']);
        self::assertSame([
            'assembly_release_id' => 'rel-now',
            'assembly_sha256' => str_repeat('a', 64),
            'state_version' => 11,
            'authz_version' => 4,
            'plugins' => [[
                'app' => 'sand-hello',
                'version' => '0.1.0',
                'state' => 'enabled',
                'derived_state' => 'ready',
                'state_version' => 3,
                'route_prefix' => '/api/admin/v1/plugin/sand-hello/',
                'frontend_route_prefix' => '/plugin/sand-hello/',
                'frontend_entry' => 'sand-hello',
                'menu_keys' => [
                    'plugin:sand-hello',
                    'plugin:sand-hello:home',
                    'plugin:sand-hello:more',
                    'plugin:sand-hello:more:about',
                ],
                'extension_slots' => [],
                'active_release_id' => 'rel-now',
            ]],
        ], $data);

        $connection->update('sand_system_plugin', ['state' => 'disabled', 'state_version' => 4], ['code' => 'sand-hello']);
        $data = $this->runtime($ops, PluginRuntimeState::Ready);
        self::assertSame([], $data['plugins'], '停用后立即撤下');
        self::assertSame(12, $data['state_version']);
    }

    public function testRuntimeManifestReportsMissingFiles(): void
    {
        $data = $this->runtime(new PackageOps($this->ledger(), $this->manifests()), PluginRuntimeState::FilesMissing);

        self::assertIsArray($data['plugins']);
        $plugin = $data['plugins'][0] ?? null;
        self::assertIsArray($plugin);
        self::assertSame('files_missing', $plugin['derived_state']);
        self::assertNull($plugin['frontend_entry']);
        self::assertSame(['plugin:sand-hello'], $plugin['menu_keys']);
    }

    /** @return array<array-key, mixed> */
    private function runtime(PackageOps $ops, PluginRuntimeState $state): array
    {
        $assembly = new RuntimeAssembly('rel-now', str_repeat('a', 64));
        $data = $ops->runtimeManifest($assembly, new FakeRuntimeProbe($state), 4, 'req-2')['body']['data'] ?? null;
        self::assertIsArray($data);

        return $data;
    }

    private function ledger(): Connection
    {
        $connection = PluginLedgerSchema::open();
        $connection->executeStatement('CREATE TABLE sand_system_lifecycle_request (id INTEGER PRIMARY KEY, target_code VARCHAR(64), state VARCHAR(16))');
        $connection->insert('sand_system_lifecycle_request', ['target_code' => 'sand-hello', 'state' => 'running']);
        foreach ([
            ['code' => 'sand-hello', 'name' => '你好', 'version' => '0.1.0', 'state' => 'installed', 'state_version' => 3, 'publisher_key_id' => 'kid-1'],
            ['code' => 'sand-off', 'name' => '停用插件', 'version' => '1.0.0', 'state' => 'disabled', 'state_version' => 2],
            ['code' => 'sand-gone', 'name' => '已卸载插件', 'version' => '2.0.0', 'state' => 'uninstalled', 'state_version' => 6],
        ] as $row) {
            $connection->insert('sand_system_plugin', $row);
        }

        return $connection;
    }

    private function manifests(): PluginManifestLoader
    {
        return new PluginManifestLoader(__DIR__ . '/../../../Fixtures/plugin', static function (string $message): void {
        });
    }

    /**
     * @param array{status: int, body: array<string, mixed>} $outcome
     *
     * @return list<array<array-key, mixed>>
     */
    private function items(array $outcome): array
    {
        self::assertSame(200, $outcome['status']);
        $data = $outcome['body']['data'] ?? null;
        self::assertIsArray($data);
        self::assertIsArray($data['items']);
        $items = [];
        foreach ($data['items'] as $item) {
            self::assertIsArray($item);
            $items[] = $item;
        }

        return $items;
    }

    public function testGuardRejectsGuestAndNonSuper(): void
    {
        $this->opsOn();
        $guest = new OrgActor(0, '游客', null, false, []);
        $denied = $this->ops()->install('flow', $guest, 'req-3');
        self::assertSame(401, $denied['status']);
        self::assertSame(ErrorCodeRegistry::UNAUTHENTICATED, $denied['body']['code']);

        $plain = new OrgActor(3, '普通管理员', null, false, ['*']);
        foreach ([
            fn (): array => $this->ops()->install('flow', $plain, 'req-3'),
            fn (): array => $this->ops()->upgrade('flow', $plain, 'req-3'),
            fn (): array => $this->ops()->uninstall('flow', true, $plain, 'req-3'),
            fn (): array => $this->ops()->upgradeAll($plain, 'req-3'),
            fn (): array => $this->ops()->upload('pack.json', '{}', $plain, 'req-3'),
        ] as $call) {
            $denied = $call();
            self::assertSame(403, $denied['status']);
            self::assertSame(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, $denied['body']['code']);
        }
    }

    /** 连接未初始化，任何一次库访问都会直接 Error：拒绝必须发生在全部读写之前。 */
    public function testWebWriteIsRefusedRegardlessOfSwitch(): void
    {
        foreach (['', '0', '1'] as $switch) {
            putenv('SAND_PACKAGE_OPS=' . $switch);
            $ops = $this->ops();
            foreach ([
                $ops->install('flow', $this->super, 'req-4'),
                $ops->upgrade('flow', $this->super, 'req-4'),
                $ops->uninstall('flow', false, $this->super, 'req-4'),
                $ops->uninstall('flow', true, $this->super, 'req-4'),
                $ops->upgradeAll($this->super, 'req-4'),
                $ops->upload('pack.json', '{"code":"flow"}', $this->super, 'req-4'),
            ] as $denied) {
                self::assertSame(403, $denied['status']);
                self::assertSame(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, $denied['body']['code']);
                self::assertSame(ErrorText::detail('package_web_unsupported'), $denied['body']['message']);
            }

            $denied = $ops->startUpdate($this->super, 'req-4');
            self::assertSame(403, $denied['status']);
            self::assertSame(ErrorCodeRegistry::SYSTEM_UPDATE_OPERATION_FORBIDDEN, $denied['body']['code']);
            self::assertSame(ErrorText::detail('system_update_web_unsupported'), $denied['body']['message']);
        }
    }

    public function testAdvanceNoopsBeforeStorage(): void
    {
        $this->opsOff();
        // 开关关闭：连连接都不碰即返回（触达未初始化连接会 Error）
        $this->ops()->advance('1b9d6bcd-bbfd-4b2d-9b5d-ab8dfbbd4bed');

        $this->opsOn();
        // 非法编号正则拦截，同样不触库
        $this->ops()->advance('not-an-id');

        $this->addToAssertionCount(1);
    }
}
