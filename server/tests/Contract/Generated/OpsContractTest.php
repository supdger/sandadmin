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
final class OpsContractTest extends TestCase
{
    /** @return list<array{0: string, 1: string, 2: string}> */
    public static function operationProvider(): array
    {
        return [
            ['opsConfigTransferExportsIndex', 'GET', '/api/admin/v1/ops/config-transfers/exports'],
            ['opsConfigTransferExportCreate', 'POST', '/api/admin/v1/ops/config-transfers/exports'],
            ['opsConfigTransferExportDownload', 'GET', '/api/admin/v1/ops/config-transfers/exports/{task_id}/download'],
            ['opsConfigTransferImportPrecheck', 'POST', '/api/admin/v1/ops/config-transfers/imports/precheck'],
            ['opsConfigTransferImportConfirm', 'POST', '/api/admin/v1/ops/config-transfers/imports/{batch_id}/confirm'],
            ['opsPluginsInstalledIndex', 'GET', '/api/admin/v1/ops/plugins/installed'],
            ['opsPluginDependencyMatrix', 'GET', '/api/admin/v1/ops/plugins/dependency-matrix'],
            ['opsPluginEnable', 'POST', '/api/admin/v1/ops/plugins/{code}/enable'],
            ['opsPluginDisable', 'POST', '/api/admin/v1/ops/plugins/{code}/disable'],
            ['opsOpenApiKeysIndex', 'GET', '/api/admin/v1/ops/open-platform/api-keys'],
            ['opsOpenApiKeyIssue', 'POST', '/api/admin/v1/ops/open-platform/api-keys'],
            ['opsOpenApiKeyRotate', 'POST', '/api/admin/v1/ops/open-platform/api-keys/{key_id}/rotate'],
            ['opsOpenApiKeyRevoke', 'POST', '/api/admin/v1/ops/open-platform/api-keys/{key_id}/revoke'],
            ['opsWebhookDeliveriesIndex', 'GET', '/api/admin/v1/ops/open-platform/webhook-deliveries'],
            ['opsTaskRunsIndex', 'GET', '/api/admin/v1/ops/task-runs'],
            ['opsTaskRunLogs', 'GET', '/api/admin/v1/ops/task-runs/{task_id}/logs'],
            ['opsTaskRunRetry', 'POST', '/api/admin/v1/ops/task-runs/{task_id}/retry'],
            ['opsSchedulesIndex', 'GET', '/api/admin/v1/ops/schedules'],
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
            'ops:config-transfer:index',
            'ops:config-transfer:export',
            'ops:config-transfer:import',
            'ops:plugin-ecosystem:index',
            'ops:plugin-ecosystem:enable',
            'ops:plugin-ecosystem:disable',
            'ops:open-platform:index',
            'ops:open-platform:issue',
            'ops:open-platform:rotate',
            'ops:open-platform:revoke',
            'ops:task:index',
            'ops:task:retry',
        ];
        // array_diff 断言在空清单时也产生断言（防 risky）
        self::assertSame([], array_diff($codes, PermissionRegistry::CODES),
            '存在未进注册表的权限码');
    }

    public function testErrorCodesRegistered(): void
    {
        $codes = [
            'TRANSFER_BATCH_NOT_FOUND',
            'PLUGIN_NOT_FOUND',
            'PLUGIN_STATE_INVALID',
            'NOT_FOUND',
            'TASK_RUN_NOT_FOUND',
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
