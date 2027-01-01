<?php

declare(strict_types=1);

// <contract-generated> 本文件由 tools/contract-build 生成，请勿手改；
// 改了会在契约一致性门禁（tools/contract-build --check）被打回。
// 源: contract/openapi.yaml
// 源哈希: sha256:fc780d8f1595f56ad2a841eb9a46cae66f5c17b8305e36b2a6c3a908d4912864
// 生成器: contract-build v1

namespace Sandadmin\Tests\Contract\Generated;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Tests\Contract\ContractAssertions;

/** 机械断言：路由注册、权限声明、错误码登记必跑；成功路径不假绿。 */
final class PluginsContractTest extends TestCase
{
    /** @return list<array{0: string, 1: string, 2: string}> */
    public static function operationProvider(): array
    {
        return [
            ['pluginsOverview', 'GET', '/api/admin/v1/plugins/overview'],
            ['pluginsMarket', 'GET', '/api/admin/v1/plugins/market'],
            ['pluginsInstalled', 'GET', '/api/admin/v1/plugins/installed'],
            ['pluginsUpgradeAll', 'POST', '/api/admin/v1/plugins/upgrade-all'],
            ['pluginsUpload', 'POST', '/api/admin/v1/plugins/upload'],
            ['pluginsShow', 'GET', '/api/admin/v1/plugins/{plugin_code}'],
            ['pluginsInstall', 'POST', '/api/admin/v1/plugins/{plugin_code}/install'],
            ['pluginsUpgrade', 'POST', '/api/admin/v1/plugins/{plugin_code}/upgrade'],
            ['pluginsUninstall', 'POST', '/api/admin/v1/plugins/{plugin_code}/uninstall'],
        ];
    }

    #[DataProvider('operationProvider')]
    public function testRoutesRegistered(string $operationId, string $method, string $path): void
    {
        ContractAssertions::assertRouteRegistered($method, $path, $operationId);
    }

    public function testPermissionsDeclared(): void
    {
        $codes = [
        ];
        // array_diff 断言在空清单时也产生断言（防 risky）
        self::assertSame([], array_diff($codes, PermissionRegistry::CODES),
            '存在未进注册表的权限码');
    }

    public function testErrorCodesRegistered(): void
    {
        $codes = [
            'PLUGIN_BUSY',
            'UPDATE_NOT_AVAILABLE',
            'PLUGIN_OPERATION_FORBIDDEN',
            'SUDO_REQUIRED',
            'PLUGIN_PACKAGE_INVALID',
            'PLUGIN_MIGRATIONS_FORBIDDEN',
            'PLUGIN_ALREADY_INSTALLED',
            'PLUGIN_NOT_FOUND',
            'PLUGIN_VERSION_INCOMPATIBLE',
            'PLUGIN_NOT_INSTALLED',
            'SUDO_CHALLENGE_INVALID',
            'SUDO_CHALLENGE_CONSUMED',
            'NETWORK_BOUNDARY_REJECTED',
            'IDEMPOTENCY_KEY_REUSED',
            'STALE_VERSION',
        ];
        self::assertSame([], array_diff($codes, ErrorCodeRegistry::ALL),
            '存在未进注册表的错误码');
    }

    #[DataProvider('operationProvider')]
    public function testSuccessPath(string $operationId, string $method, string $path): void
    {
        self::markTestIncomplete("TODO(契约测试): {$operationId} {$method} {$path} 成功路径待补夹具");
    }
}
