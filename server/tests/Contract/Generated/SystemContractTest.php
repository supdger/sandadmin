<?php

declare(strict_types=1);

// <contract-generated> 本文件由 tools/contract-build 生成，请勿手改；
// 改了会在契约一致性门禁（tools/contract-build --check）被打回。
// 源: contract/openapi.yaml
// 源哈希: sha256:40aa6bf1dba1e42ebdd5e9210620fecd828d4b778f8ff05ccfe18522bafda17e
// 生成器: contract-build v1

namespace Sandadmin\Tests\Contract\Generated;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Tests\Contract\ContractAssertions;
use Sandadmin\Tests\Contract\ContractSuccessFixtures;

/** 机械断言：路由注册、权限声明、错误码登记必跑；成功路径不假绿。 */
final class SystemContractTest extends TestCase
{
    /** @return list<array{0: string, 1: string, 2: string}> */
    public static function operationProvider(): array
    {
        return [
            ['healthLive', 'GET', '/health/live'],
            ['healthReady', 'GET', '/health/ready'],
            ['healthRelease', 'GET', '/health/release'],
            ['mcpInvoke', 'POST', '/api/admin/mcp'],
            ['metricsIndex', 'GET', '/health/metrics'],
            ['schedulesIndex', 'GET', '/api/admin/v1/schedules'],
            ['scheduleRunsIndex', 'GET', '/api/admin/v1/schedules/{code}/runs'],
            ['serviceMonitorShow', 'GET', '/api/admin/v1/service-monitor'],
            ['systemConfigsIndex', 'GET', '/api/admin/v1/system/configs'],
            ['systemConfigsStore', 'POST', '/api/admin/v1/system/configs'],
            ['systemConfigsShow', 'GET', '/api/admin/v1/system/configs/{config_id}'],
            ['systemConfigsUpdate', 'PUT', '/api/admin/v1/system/configs/{config_id}'],
            ['systemConfigsDestroy', 'DELETE', '/api/admin/v1/system/configs/{config_id}'],
            ['appearanceSettingsShow', 'GET', '/api/admin/v1/settings/appearance'],
            ['appearanceSettingsSave', 'PUT', '/api/admin/v1/settings/appearance'],
            ['systemUpdateStatus', 'GET', '/api/admin/v1/system/update/status'],
            ['systemUpdatePackageUpload', 'POST', '/api/admin/v1/system/update/upload'],
            ['systemUpdateCheck', 'POST', '/api/admin/v1/system/update/check'],
            ['systemUpdateProbe', 'GET', '/api/admin/v1/system/update/probe'],
            ['systemUpdateStart', 'POST', '/api/admin/v1/system/update/start'],
            ['scheduledTasksUpdate', 'PUT', '/api/admin/v1/scheduled-tasks/{code}'],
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
            'ops:task:index',
            'system:monitor:index',
            'system:config:index',
            'system:config:create',
            'system:config:update',
            'system:config:delete',
            'system:settings:index',
            'system:settings:update',
        ];
        // array_diff 断言在空清单时也产生断言（防 risky）
        self::assertSame([], array_diff($codes, PermissionRegistry::CODES),
            '存在未进注册表的权限码');
    }

    public function testErrorCodesRegistered(): void
    {
        $codes = [
            'MCP_UNAUTHORIZED',
            'MCP_ORIGIN_REJECTED',
            'MCP_FORBIDDEN',
            'MCP_RATE_LIMITED',
            'MCP_IDEMPOTENCY_REQUIRED',
            'MCP_HIGH_RISK_NOT_OPEN',
            'PERMISSION_DENIED',
            'NOT_FOUND',
            'STALE_VERSION',
            'PLUGIN_PACKAGE_INVALID',
            'UPDATE_NOT_AVAILABLE',
            'SYSTEM_UPDATE_OPERATION_FORBIDDEN',
            'PLUGIN_BUSY',
            'TASK_NOT_FOUND',
            'TASK_SCHEDULE_INVALID',
        ];
        self::assertSame([], array_diff($codes, ErrorCodeRegistry::ALL),
            '存在未进注册表的错误码');
    }

    #[DataProvider('operationProvider')]
    public function testSuccessPath(string $operationId, string $method, string $path): void
    {
        if (!ContractSuccessFixtures::has($operationId)) {
            self::markTestIncomplete("TODO(契约测试): {$operationId} {$method} {$path} 成功路径待补夹具");
        }
        ContractSuccessFixtures::run($operationId);
    }
}
