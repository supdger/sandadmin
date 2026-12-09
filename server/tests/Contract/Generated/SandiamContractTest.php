<?php

declare(strict_types=1);

// <contract-generated> 本文件由 tools/contract-build 生成，请勿手改；
// 改了会在契约一致性门禁（tools/contract-build --check）被打回。
// 源: contract/openapi.yaml
// 源哈希: sha256:9c3545299a2a31637b0a17c4ea577aad2a1fbc2c98f852b08f3f65d6fdb9f31e
// 生成器: contract-build v1

namespace Sandadmin\Tests\Contract\Generated;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Tests\Contract\ContractAssertions;
use Sandadmin\Tests\Contract\SandiamContractFlow;

/** 机械断言：路由注册、权限声明、错误码登记必跑；成功路径不假绿。 */
final class SandiamContractTest extends TestCase
{
    /** @return list<array{0: string, 1: string, 2: string}> */
    public static function operationProvider(): array
    {
        return [
            ['iamUsersRegister', 'POST', '/api/iam/v1/users/register'],
            ['iamAuthLogin', 'POST', '/api/iam/v1/auth/login'],
            ['iamUsersMe', 'GET', '/api/iam/v1/users/me'],
            ['iamUsersUpdateMe', 'PUT', '/api/iam/v1/users/me'],
            ['iamUsersFreezeMe', 'POST', '/api/iam/v1/users/me/freeze'],
            ['iamOauthAuthorize', 'GET', '/api/iam/v1/oauth/authorize'],
            ['iamOauthToken', 'POST', '/api/iam/v1/oauth/token'],
            ['iamJwks', 'GET', '/.well-known/jwks.json'],
            ['iamOidcDiscovery', 'GET', '/.well-known/openid-configuration'],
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
        ];
        self::assertSame([], array_diff($codes, ErrorCodeRegistry::ALL),
            '存在未进注册表的错误码');
    }

    #[DataProvider('operationProvider')]
    public function testSuccessPath(string $operationId, string $method, string $path): void
    {
        SandiamContractFlow::assertSuccess($operationId, $method, $path);
    }
}
