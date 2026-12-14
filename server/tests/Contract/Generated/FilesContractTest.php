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
final class FilesContractTest extends TestCase
{
    /** @return list<array{0: string, 1: string, 2: string}> */
    public static function operationProvider(): array
    {
        return [
            ['filesStore', 'POST', '/api/admin/v1/files'],
            ['filesIndex', 'GET', '/api/admin/v1/files'],
            ['fileUploadSessionsStore', 'POST', '/api/admin/v1/file-upload-sessions'],
            ['fileUploadSessionsShow', 'GET', '/api/admin/v1/file-upload-sessions/{upload_session_id}'],
            ['fileUploadSessionsAbort', 'DELETE', '/api/admin/v1/file-upload-sessions/{upload_session_id}'],
            ['fileUploadSessionsWriteChunk', 'PUT', '/api/admin/v1/file-upload-sessions/{upload_session_id}/chunks/{chunk_index}'],
            ['fileUploadSessionsComplete', 'POST', '/api/admin/v1/file-upload-sessions/{upload_session_id}/complete'],
            ['filesShow', 'GET', '/api/admin/v1/files/{file_id}'],
            ['filesDestroy', 'DELETE', '/api/admin/v1/files/{file_id}'],
            ['filesTemporaryUrl', 'POST', '/api/admin/v1/files/{file_id}/temporary-url'],
            ['fileObjectsDownload', 'GET', '/api/admin/v1/file-objects/download'],
            ['filesDownload', 'GET', '/api/admin/v1/files/{file_id}/download'],
            ['filesCleanup', 'POST', '/api/admin/v1/files/cleanup'],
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
            'system:file:index',
            'system:file:delete',
            'system:file:cleanup',
        ];
        // array_diff 断言在空清单时也产生断言（防 risky）
        self::assertSame([], array_diff($codes, PermissionRegistry::CODES),
            '存在未进注册表的权限码');
    }

    public function testErrorCodesRegistered(): void
    {
        $codes = [
            'FILE_TOO_LARGE',
            'FILE_TYPE_NOT_ALLOWED',
            'IDEMPOTENCY_KEY_REUSED',
            'FILE_NOT_FOUND',
            'PERMISSION_DENIED',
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
