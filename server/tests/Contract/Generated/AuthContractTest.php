<?php

declare(strict_types=1);

// <contract-generated> 本文件由 tools/contract-build 生成，请勿手改；
// 改了会在契约一致性门禁（tools/contract-build --check）被打回。
// 源: contract/openapi.yaml
// 源哈希: sha256:acd49cb7194c77cffbd83fbe4b61c971b7c67efdac0f7ddea5f0623533e6a009
// 生成器: contract-build v1

namespace Sandadmin\Tests\Contract\Generated;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Tests\Contract\ContractAssertions;
use Sandadmin\Tests\Contract\ContractSuccessFixtures;

/** 机械断言：路由注册、权限声明、错误码登记必跑；成功路径不假绿。 */
final class AuthContractTest extends TestCase
{
    /** @return list<array{0: string, 1: string, 2: string}> */
    public static function operationProvider(): array
    {
        return [
            ['authRecoveryCapability', 'GET', '/api/admin/v1/auth/recovery/capability'],
            ['authRecoveryEmailLink', 'POST', '/api/admin/v1/auth/recovery/email-links'],
            ['authRecoverySmsCode', 'POST', '/api/admin/v1/auth/recovery/sms-codes'],
            ['authRecoveryVerification', 'POST', '/api/admin/v1/auth/recovery/verifications'],
            ['authRecoveryPassword', 'POST', '/api/admin/v1/auth/recovery/password'],
            ['legacyAuthCaptcha', 'GET', '/api/auth/captcha'],
            ['legacyAuthCaptchaVerify', 'POST', '/api/auth/captcha/verify'],
            ['legacyAuthLogin', 'POST', '/api/auth/login'],
            ['legacyAuthLogout', 'POST', '/api/auth/logout'],
            ['legacyAuthPasswordPolicy', 'GET', '/api/auth/password/policy'],
            ['legacyAuthForceChangePassword', 'POST', '/api/auth/password/force-change'],
            ['authCaptcha', 'GET', '/api/admin/v1/auth/captcha'],
            ['authCaptchaVerify', 'POST', '/api/admin/v1/auth/captcha/verify'],
            ['authLogin', 'POST', '/api/admin/v1/auth/login'],
            ['authRefresh', 'POST', '/api/admin/v1/auth/refresh'],
            ['authLogout', 'POST', '/api/admin/v1/auth/logout'],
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
            'RECOVERY_UNAVAILABLE',
            'RECOVERY_TOKEN_INVALID',
            'CAPTCHA_INVALID',
            'CREDENTIAL_INVALID',
            'MFA_CODE_INVALID',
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
