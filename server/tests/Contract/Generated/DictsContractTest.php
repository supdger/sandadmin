<?php

declare(strict_types=1);

// <contract-generated> 本文件由 tools/contract-build 生成，请勿手改；
// 改了会在契约一致性门禁（tools/contract-build --check）被打回。
// 源: contract/openapi.yaml
// 源哈希: sha256:e3075ee8350d75f38e41293fd9dc340c6a1203bddbbf2702f5ae358336be30a7
// 生成器: contract-build v1

namespace Sandadmin\Tests\Contract\Generated;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Tests\Contract\ContractAssertions;
use Sandadmin\Tests\Contract\ContractSuccessFixtures;

/** 机械断言：路由注册、权限声明、错误码登记必跑；成功路径不假绿。 */
final class DictsContractTest extends TestCase
{
    /** @return list<array{0: string, 1: string, 2: string}> */
    public static function operationProvider(): array
    {
        return [
            ['dictsIndex', 'GET', '/api/admin/v1/dicts'],
            ['dictsStore', 'POST', '/api/admin/v1/dicts'],
            ['dictsShow', 'GET', '/api/admin/v1/dicts/{type_id}'],
            ['dictsUpdate', 'PUT', '/api/admin/v1/dicts/{type_id}'],
            ['dictsDestroy', 'DELETE', '/api/admin/v1/dicts/{type_id}'],
            ['dictsStoreItem', 'POST', '/api/admin/v1/dicts/{type_id}/items'],
            ['dictsSortItems', 'PUT', '/api/admin/v1/dicts/items/sort'],
            ['dictsUpdateItem', 'PUT', '/api/admin/v1/dicts/items/{item_id}'],
            ['dictsDestroyItem', 'DELETE', '/api/admin/v1/dicts/items/{item_id}'],
            ['dictsItemStatus', 'PUT', '/api/admin/v1/dicts/items/{item_id}/status'],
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
            'system:dict:index',
            'system:dict:create',
            'system:dict:update',
            'system:dict:delete',
        ];
        // array_diff 断言在空清单时也产生断言（防 risky）
        self::assertSame([], array_diff($codes, PermissionRegistry::CODES),
            '存在未进注册表的权限码');
    }

    public function testErrorCodesRegistered(): void
    {
        $codes = [
            'DICT_TYPE_TAKEN',
            'IDEMPOTENCY_KEY_REUSED',
            'NOT_FOUND',
            'DICT_ITEM_TAKEN',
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
