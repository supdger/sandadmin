<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use plugin\lvxu\app\ai\LvxuAiExtension;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\RequestContext;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Module\Ai\AiAdminController;
use Sandadmin\Module\Ai\AiExtensionCatalog;
use Sandadmin\Module\Ai\AiModuleFactory;
use Sandadmin\Tests\Support\Ai\SequenceIdSource;
use Sandadmin\Tests\Support\FixedClock;
use support\Request;

/** 用真实 DBAL 连接、真实权限表查询与真实控制器装配验证 agents 后台入口。 */
final class AgentsEndpointTest extends TestCase
{
    public function testGetAgentsListsLvxuCaseAssistant(): void
    {
        $routeSource = file_get_contents(dirname(__DIR__, 4) . '/plugin/sandadmin/config/route.generated.php');
        self::assertIsString($routeSource);
        self::assertStringContainsString("Route::get('/api/admin/v1/ai/agents', [AiAdminController::class, 'agentsIndex']);", $routeSource);

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        try {
            $this->createPermissionSchema($connection);
            $this->seedActor($connection);
            $aiConfig = require dirname(__DIR__, 2) . '/config/ai.php';
            self::assertIsArray($aiConfig);
            $extensions = AiExtensionCatalog::fromPluginConfig(['lvxu' => ['ai' => $aiConfig]]);
            self::assertCount(1, $extensions->extensions);
            self::assertInstanceOf(LvxuAiExtension::class, $extensions->extensions[0]);
            $factory = AiModuleFactory::fromConnection(
                $connection,
                keys: EnvKeyProvider::fromSpec('v1=' . base64_encode(str_repeat('k', 32)), ''),
                ids: new SequenceIdSource(1),
                clock: new FixedClock(),
                extensions: $extensions,
            );
            $contexts = new RequestContextStore();
            $contexts->set(new RequestContext(new AuthenticatedUser('7', 1), 'req-lvxu-agents'));
            $controller = new AiAdminController($factory, $contexts);
            $request = new Request("GET /api/admin/v1/ai/agents HTTP/1.1\r\nHost: example.test\r\n\r\n");

            $response = $controller->agentsIndex($request);

            self::assertSame(200, $response->getStatusCode());
            $body = json_decode((string) $response->rawBody(), true);
            self::assertIsArray($body);
            self::assertSame('OK', $body['code'] ?? null);
            $data = $body['data'] ?? null;
            self::assertIsArray($data);
            $items = $data['items'] ?? null;
            self::assertIsArray($items);
            self::assertCount(1, $items, '未授权宿主默认 Agent 时不应混进结果');
            $agent = $items[0];
            self::assertIsArray($agent);
            self::assertSame('lvxu.case_assistant', $agent['key'] ?? null);
            self::assertSame('lvxu', $agent['owner'] ?? null);
            self::assertSame(['lvxu_case_lookup', 'knowledge_search'], $agent['tools'] ?? null);
            self::assertSame(['lvxu:statute', 'lvxu:case'], $agent['knowledge_scopes'] ?? null);
        } finally {
            (new RequestContextStore())->clear();
            $connection->close();
        }
    }

    private function createPermissionSchema(Connection $connection): void
    {
        $connection->executeStatement('CREATE TABLE sand_system_user (id INTEGER PRIMARY KEY, is_super INTEGER NOT NULL, status INTEGER NOT NULL, delete_time TEXT NULL)');
        $connection->executeStatement('CREATE TABLE sand_system_role (id INTEGER PRIMARY KEY, status INTEGER NOT NULL)');
        $connection->executeStatement('CREATE TABLE sand_system_user_role (user_id INTEGER NOT NULL, role_id INTEGER NOT NULL)');
        $connection->executeStatement('CREATE TABLE sand_system_role_permission (role_id INTEGER NOT NULL, permission_code TEXT NOT NULL)');
    }

    private function seedActor(Connection $connection): void
    {
        $connection->insert('sand_system_user', ['id' => 7, 'is_super' => 0, 'status' => 1, 'delete_time' => null]);
        $connection->insert('sand_system_role', ['id' => 3, 'status' => 1]);
        $connection->insert('sand_system_user_role', ['user_id' => 7, 'role_id' => 3]);
        $connection->insert('sand_system_role_permission', ['role_id' => 3, 'permission_code' => 'ai:conversation:index']);
        $connection->insert('sand_system_role_permission', ['role_id' => 3, 'permission_code' => 'lvxu:assistant:chat']);
    }
}
