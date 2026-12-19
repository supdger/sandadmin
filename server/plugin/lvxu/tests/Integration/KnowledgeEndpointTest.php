<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\tests\Integration;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use plugin\lvxu\app\controller\KnowledgeController;
use plugin\lvxu\tests\LvxuTestKit;
use Sandadmin\Domain\Ai\AiKnowledgeDocument;
use Sandadmin\Domain\Ai\AiKnowledgeRegistry;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\RequestContext;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Ai\DatabasePermissionProbe;
use Sandadmin\Module\Ai\AiKnowledgeService;
use Sandadmin\Tests\Support\Ai\MemoryKnowledgeCatalog;
use Sandadmin\Tests\Support\Ai\MemoryKnowledgeProvider;
use Sandadmin\Tests\Support\FakeIdempotencyStore;

/** 知识库控制器链路：真实权限拦截 + SandAI 知识门面 + 内存检索引擎验证作用域隔离。 */
final class KnowledgeEndpointTest extends TestCase
{
    public function testStoreSearchPermissionAndScopeIsolation(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $contexts = new RequestContextStore();
        try {
            LvxuTestKit::createPermissionSchema($connection);
            LvxuTestKit::seedActor($connection, ['lvxu:knowledge:search']);
            $contexts->set(new RequestContext(new AuthenticatedUser('7', 1), 'req-lvxu-knowledge'));
            $catalog = new MemoryKnowledgeCatalog();
            $provider = new MemoryKnowledgeProvider('database');
            $engines = new AiKnowledgeRegistry();
            $engines->register($provider);
            $knowledge = new AiKnowledgeService($catalog, $engines);
            $controller = new KnowledgeController($knowledge, new DatabasePermissionProbe($connection), $contexts, new FakeIdempotencyStore(), $connection);

            $document = [
                'scope' => 'lvxu:statute',
                'source_key' => 'civil-188',
                'title' => '《中华人民共和国民法典》第一百八十八条',
                'content' => '向人民法院请求保护民事权利的诉讼时效期间为三年。',
                'source_uri' => '/lvxu/statute/civil-188',
                'metadata' => ['kind' => 'statute'],
            ];
            $denied = $controller->store(LvxuTestKit::jsonRequest('POST', '/api/admin/v1/plugin/lvxu/knowledge/documents', $document), null, null);
            self::assertSame(403, $denied->getStatusCode());

            $connection->insert('sand_system_role_permission', ['role_id' => 3, 'permission_code' => 'lvxu:knowledge:create']);
            $storedResponse = $controller->store(LvxuTestKit::jsonRequest('POST', '/api/admin/v1/plugin/lvxu/knowledge/documents', $document, ['Idempotency-Key' => 'knowledge-create-1']), null, null);
            self::assertSame(200, $storedResponse->getStatusCode());
            $stored = LvxuTestKit::arrayValue(self::body($storedResponse), 'data');
            self::assertSame('lvxu:statute', LvxuTestKit::stringValue($stored, 'scope'));
            self::assertGreaterThan(0, LvxuTestKit::intValue($stored, 'chunk_count'));

            $replayedStore = $controller->store(LvxuTestKit::jsonRequest('POST', '/api/admin/v1/plugin/lvxu/knowledge/documents', $document, ['Idempotency-Key' => 'knowledge-create-1']), null, null);
            self::assertSame(200, $replayedStore->getStatusCode());
            self::assertSame(LvxuTestKit::stringValue($stored, 'document_id'), LvxuTestKit::stringValue(LvxuTestKit::arrayValue(self::body($replayedStore), 'data'), 'document_id'));

            $foreign = $catalog->create(1, 'sandadmin:system', 'system_docs', '系统知识库', 'database', null);
            $knowledge->upsertDocument(1, $foreign->id, new AiKnowledgeDocument(
                'system-limit',
                '宿主系统时效说明',
                '诉讼时效 诉讼时效 诉讼时效：这是宿主系统作用域内容，律序检索不得越权读到。',
                '',
                [],
            ));

            $searchResponse = $controller->search(LvxuTestKit::jsonRequest('GET', '/api/admin/v1/plugin/lvxu/knowledge/documents?query=' . rawurlencode('诉讼时效')), null, null);
            self::assertSame(200, $searchResponse->getStatusCode());
            $hits = LvxuTestKit::arrayListValue(LvxuTestKit::arrayValue(self::body($searchResponse), 'data'), 'hits');
            self::assertCount(1, $hits, '检索结果不得混入宿主系统作用域文档');
            self::assertSame(1, LvxuTestKit::intValue($hits[0], 'index'));
            self::assertSame($document['title'], LvxuTestKit::stringValue($hits[0], 'title'));

            $badScope = $controller->store(LvxuTestKit::jsonRequest('POST', '/api/admin/v1/plugin/lvxu/knowledge/documents', array_merge($document, ['scope' => 'sandadmin:system'])), null, null);
            self::assertSame(422, $badScope->getStatusCode());
            self::assertArrayHasKey('scope', LvxuTestKit::arrayValue(self::body($badScope), 'fields'));

            $longByteKey = array_merge($document, ['source_key' => str_repeat('法', 100)]);
            $badKey = $controller->store(LvxuTestKit::jsonRequest('POST', '/api/admin/v1/plugin/lvxu/knowledge/documents', $longByteKey), null, null);
            self::assertSame(422, $badKey->getStatusCode());
            self::assertArrayHasKey('source_key', LvxuTestKit::arrayValue(self::body($badKey), 'fields'));

            $badUri = $controller->store(LvxuTestKit::jsonRequest('POST', '/api/admin/v1/plugin/lvxu/knowledge/documents', array_merge($document, ['source_uri' => 'https://example.com/a b'])), null, null);
            self::assertSame(422, $badUri->getStatusCode());
            self::assertArrayHasKey('source_uri', LvxuTestKit::arrayValue(self::body($badUri), 'fields'));

            $badMetadata = $controller->store(LvxuTestKit::jsonRequest('POST', '/api/admin/v1/plugin/lvxu/knowledge/documents', array_merge($document, ['metadata' => ['kind' => str_repeat('长', 256)]])), null, null);
            self::assertSame(422, $badMetadata->getStatusCode());
            self::assertArrayHasKey('metadata', LvxuTestKit::arrayValue(self::body($badMetadata), 'fields'));

            $orgOneCollections = $catalog->listAll(1, 'lvxu:statute');
            self::assertCount(1, $orgOneCollections);
            self::assertSame([], $catalog->listAll(2), '知识库集合按组织隔离');
        } finally {
            $contexts->clear();
            $connection->close();
        }
    }

    /** @return array<string,mixed> */
    private static function body(\support\Response $response): array
    {
        $decoded = json_decode((string) $response->rawBody(), true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('测试响应不是 JSON 对象');
        }
        $clean = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }
}
