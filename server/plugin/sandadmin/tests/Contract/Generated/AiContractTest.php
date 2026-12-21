<?php

declare(strict_types=1);

// <contract-generated> 本文件由 tools/contract-build 生成，请勿手改；
// 改了会在契约一致性门禁（tools/contract-build --check）被打回。
// 源: contract/openapi.yaml
// 源哈希: sha256:70283a4e7f4fa03427fa046ef217fa13d42265680b3244995c36ade55ea163af
// 生成器: contract-build v1

namespace Sandadmin\Tests\Contract\Generated;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Tests\Contract\ContractAssertions;

/** 机械断言：路由注册、权限声明、错误码登记必跑；成功路径不假绿。 */
final class AiContractTest extends TestCase
{
    /** @return list<array{0: string, 1: string, 2: string}> */
    public static function operationProvider(): array
    {
        return [
            ['aiProvidersIndex', 'GET', '/api/admin/v1/ai/providers'],
            ['aiProvidersStore', 'POST', '/api/admin/v1/ai/providers'],
            ['aiProviderOptionsIndex', 'GET', '/api/admin/v1/ai/providers/enabled'],
            ['aiProvidersUpdate', 'PUT', '/api/admin/v1/ai/providers/{provider_id}'],
            ['aiProvidersDestroy', 'DELETE', '/api/admin/v1/ai/providers/{provider_id}'],
            ['aiProvidersTest', 'POST', '/api/admin/v1/ai/providers/{provider_id}/test'],
            ['aiAgentsIndex', 'GET', '/api/admin/v1/ai/agents'],
            ['aiKnowledgeCollectionsIndex', 'GET', '/api/admin/v1/ai/knowledge/collections'],
            ['aiKnowledgeDocumentsIndex', 'GET', '/api/admin/v1/ai/knowledge/collections/{collection_id}/documents'],
            ['aiKnowledgeDocumentsStore', 'POST', '/api/admin/v1/ai/knowledge/collections/{collection_id}/documents'],
            ['aiKnowledgeChunksShow', 'GET', '/api/admin/v1/ai/knowledge/chunks/{chunk_id}'],
            ['aiKnowledgeSearch', 'POST', '/api/admin/v1/ai/knowledge/search'],
            ['aiConversationsIndex', 'GET', '/api/admin/v1/ai/conversations'],
            ['aiConversationsStore', 'POST', '/api/admin/v1/ai/conversations'],
            ['aiConversationsStream', 'POST', '/api/admin/v1/ai/conversations/stream'],
            ['aiConversationsUpdate', 'PUT', '/api/admin/v1/ai/conversations/{conversation_id}'],
            ['aiConversationsDestroy', 'DELETE', '/api/admin/v1/ai/conversations/{conversation_id}'],
            ['aiConversationsMessages', 'GET', '/api/admin/v1/ai/conversations/{conversation_id}/messages'],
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
            'ai:provider:index',
            'ai:provider:create',
            'ai:conversation:index',
            'ai:provider:update',
            'ai:provider:delete',
            'ai:provider:test',
            'ai:knowledge:index',
            'ai:knowledge-document:create',
            'ai:knowledge:search',
            'ai:conversation:create',
            'ai:conversation:chat',
            'ai:conversation:update',
            'ai:conversation:delete',
        ];
        // array_diff 断言在空清单时也产生断言（防 risky）
        self::assertSame([], array_diff($codes, PermissionRegistry::CODES),
            '存在未进注册表的权限码');
    }

    public function testErrorCodesRegistered(): void
    {
        $codes = [
            'NOT_FOUND',
            'STALE_VERSION',
            'STREAM_LIMIT_REACHED',
            'IDEMPOTENCY_KEY_REUSED',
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
