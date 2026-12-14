<?php

declare(strict_types=1);

// <contract-generated> 本文件由 tools/contract-build 生成，请勿手改；
// 改了会在契约一致性门禁（tools/contract-build --check）被打回。
// 源: contract/openapi.yaml
// 源哈希: sha256:438bec593a2c4282f6b18a7033322e9acea1a4ee028384d3bb04cc79ae7e9591
// 生成器: contract-build v1

namespace Sandadmin\Tests\Contract\Generated;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Tests\Contract\ContractAssertions;
use Sandadmin\Tests\Contract\ContractSuccessFixtures;

/** 机械断言：路由注册、权限声明、错误码登记必跑；成功路径不假绿。 */
final class MeContractTest extends TestCase
{
    /** @return list<array{0: string, 1: string, 2: string}> */
    public static function operationProvider(): array
    {
        return [
            ['legacyMePreferences', 'GET', '/api/me/preferences'],
            ['legacyMeUpdatePreferences', 'PUT', '/api/me/preferences'],
            ['meSessions', 'GET', '/api/admin/v1/me/sessions'],
            ['meDeleteOtherSessions', 'DELETE', '/api/admin/v1/me/sessions'],
            ['meDeleteSession', 'DELETE', '/api/admin/v1/me/sessions/{session_id}'],
            ['mfaStatus', 'GET', '/api/admin/v1/me/mfa'],
            ['mfaDestroy', 'DELETE', '/api/admin/v1/me/mfa'],
            ['mfaEnrollmentStart', 'POST', '/api/admin/v1/me/mfa/enrollments'],
            ['mfaEnrollmentConfirm', 'POST', '/api/admin/v1/me/mfa/enrollments/confirm'],
            ['mfaRecoveryCodesReplace', 'POST', '/api/admin/v1/me/mfa/recovery-codes'],
            ['authSudoVerify', 'POST', '/api/admin/v1/auth/sudo'],
            ['authPasswordPolicy', 'GET', '/api/admin/v1/auth/password-policy'],
            ['authChangePassword', 'POST', '/api/admin/v1/auth/password/change'],
            ['meShow', 'GET', '/api/admin/v1/me'],
            ['meProfile', 'GET', '/api/admin/v1/me/profile'],
            ['meUpdateProfile', 'PUT', '/api/admin/v1/me/profile'],
            ['meMenus', 'GET', '/api/admin/v1/me/menus'],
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
            'VALIDATION_FAILED',
            'NOT_FOUND',
            'MFA_NOT_ENABLED',
            'MFA_REQUIRED',
            'MFA_ALREADY_ENABLED',
            'MFA_CODE_INVALID',
            'SUDO_VERIFICATION_FAILED',
            'MFA_ENROLLMENT_REQUIRED',
            'USER_NOT_FOUND',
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
