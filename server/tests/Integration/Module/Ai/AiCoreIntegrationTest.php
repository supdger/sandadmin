<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Ai;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Ai\AiConfirmationIssuer;
use Sandadmin\Domain\Ai\AiContextEngine;
use Sandadmin\Domain\Ai\AiMessage;
use Sandadmin\Domain\Ai\AiPromptRenderer;
use Sandadmin\Domain\Ai\AiProviderKind;
use Sandadmin\Domain\Ai\AiProviderRegistry;
use Sandadmin\Domain\Ai\AiProviderSpec;
use Sandadmin\Domain\Ai\AiRedactor;
use Sandadmin\Domain\Ai\AiRole;
use Sandadmin\Domain\Ai\AiRouteBook;
use Sandadmin\Domain\Ai\AiRouteCandidate;
use Sandadmin\Domain\Ai\AiRouter;
use Sandadmin\Domain\Ai\AiTemplateRegistry;
use Sandadmin\Domain\Ai\AiToolContext;
use Sandadmin\Domain\Ai\AiToolRegistry;
use Sandadmin\Domain\Ai\AiToolSandbox;
use Sandadmin\Domain\Ai\AiToolSpec;
use Sandadmin\Domain\Ai\AiToolTier;
use Sandadmin\Infra\Ai\DatabaseConfirmationStore;
use Sandadmin\Infra\Ai\DatabaseOrgStore;
use Sandadmin\Infra\Ai\DatabasePermissionProbe;
use Sandadmin\Infra\Ai\DatabaseQuotaStore;
use Sandadmin\Infra\Ai\DatabaseToolAudit;
use Sandadmin\Infra\Ai\DatabaseUsageRecorder;
use Sandadmin\Infra\Ai\OpenAiCompatibleProvider;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Http\CurlOutboundClient;
use Sandadmin\Infra\Id\SnowflakeGenerator;
use Sandadmin\Infra\Runtime\ScopedContextStore;
use Sandadmin\Module\Ai\AiRuntime;
use Sandadmin\Tests\Integration\Support\AiTestSchema;
use Sandadmin\Tests\Support\Ai\EchoToolHandler;
use Sandadmin\Tests\Support\Ai\LocalHttpServer;
use Sandadmin\Tests\Support\FixedClock;

/** 真实双库、真实本地 HTTP 与真实权限表的安全链路集成验证。 */
final class AiCoreIntegrationTest extends TestCase
{
    public function testRuntimeAndGateWorkTogether(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            throw new \RuntimeException('integration 套件必须有 SAND_TEST_DB_URL');
        }
        $conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        $server = null;
        $deptId = 0;
        $roleId = 0;
        $actorId = 0;
        try {
            AiTestSchema::recreate($conn);
            AiTestSchema::seedOrgs($conn, [1, 2]);
            [$deptId, $roleId, $actorId] = $this->seedActor($conn);
            $server = LocalHttpServer::start(dirname(__DIR__, 3) . '/Support/Ai/openai_test_server.php');
            $clock = new FixedClock();
            $ids = new SnowflakeGenerator(1, $clock, 10);
            $client = new CurlOutboundClient([
                'allow_private_hosts' => ['127.0.0.1'],
                'allowed_ports' => ['1024-65535'],
                'max_attempts' => 1,
                'connect_timeout_ms' => 1000,
                'total_timeout_ms' => 3000,
            ]);
            $registry = new AiProviderRegistry();
            foreach (['primary', 'backup'] as $name) {
                $registry->register(new OpenAiCompatibleProvider(
                    new AiProviderSpec($name, AiProviderKind::Local, 'model-a', $server->url, 1000000, 1000000),
                    $client,
                ));
            }
            $quota = new DatabaseQuotaStore($conn, $ids, $clock);
            $context = new ScopedContextStore();
            $runtime = new AiRuntime(
                new AiRouter($registry, new AiRouteBook([
                    'answer' => [new AiRouteCandidate('primary', 1000), new AiRouteCandidate('backup', 1000)],
                ])),
                new AiContextEngine(),
                new AiPromptRenderer(),
                new AiTemplateRegistry(),
                new DatabaseOrgStore($conn),
                $quota,
                new DatabaseUsageRecorder($conn, $ids, $clock),
                $context,
                $clock,
            );

            $result = $runtime->chat(1, 'answer', [new AiMessage(AiRole::User, 'hello')], 30, 'req-integration');

            $tools = new AiToolRegistry();
            $handler = new EchoToolHandler();
            $tools->register(new AiToolSpec(
                'danger',
                '高危写入',
                AiToolTier::HighRisk,
                'ai:tool:run',
                [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['name'],
                    'properties' => ['name' => ['type' => 'string', 'minLength' => 1]],
                ],
                null,
                $handler,
            ));
            $issuer = new AiConfirmationIssuer(str_repeat('s', 32), new DatabaseConfirmationStore($conn, $clock), $clock);
            $sandbox = new AiToolSandbox(
                $tools,
                new DatabasePermissionProbe($conn),
                new AiRedactor(),
                $issuer,
                new DatabaseToolAudit($conn, $ids, $clock),
            );
            $toolContext = new AiToolContext(1, $actorId, 'req-integration-tool');
            $arguments = ['name' => '写入目标'];
            $blocked = $sandbox->invoke($toolContext, 'danger', $arguments);
            $crossOrg = $sandbox->invoke(new AiToolContext(2, $actorId, 'req-integration-cross-org'), 'danger', $arguments);
            $allowed = $sandbox->invoke($toolContext, 'danger', $arguments, $issuer->issue($toolContext, 'danger', $arguments));

            self::assertSame('backup', $result->provider);
            self::assertSame(15, $result->usage->costMicros);
            self::assertSame(2, $this->intValue($conn->fetchOne('SELECT COUNT(*) FROM sand_ai_usage')));
            self::assertSame(15, $this->intValue($conn->fetchOne(
                'SELECT used_tokens FROM sand_ai_quota WHERE org_id = 1 AND period_month = :period',
                ['period' => '2026-11'],
            )));
            self::assertSame(0, $this->intValue($conn->fetchOne('SELECT COUNT(*) FROM sand_ai_quota_lease')));
            self::assertSame('AI_CONFIRMATION_REQUIRED', $blocked->errorCode);
            self::assertSame('AI_ORG_FORBIDDEN', $crossOrg->errorCode);
            self::assertTrue($allowed->succeeded());
            self::assertCount(1, $handler->calls());
            self::assertSame(3, $this->intValue($conn->fetchOne('SELECT COUNT(*) FROM sand_ai_tool_audit')));
            self::assertSame([], array_values(array_diff($context->keys(), ['request_context'])));
            $runtime->assertClean();

            $log = file_get_contents($server->stateFile . '.log');
            self::assertIsString($log);
            $lines = array_values(array_filter(explode("\n", trim($log)), static fn (string $line): bool => $line !== ''));
            self::assertCount(2, $lines);
            $firstRequest = json_decode($lines[0], true);
            self::assertIsArray($firstRequest);
            self::assertSame(20, $firstRequest['max_tokens'] ?? null);
        } finally {
            foreach ([$actorId] as $id) {
                if ($id > 0) {
                    $conn->delete('sand_system_user', ['id' => $id]);
                }
            }
            if ($roleId > 0) {
                $conn->delete('sand_system_role', ['id' => $roleId]);
            }
            if ($deptId > 0) {
                $conn->delete('sand_system_dept', ['id' => $deptId]);
            }
            AiTestSchema::drop($conn);
            if ($server instanceof LocalHttpServer) {
                $server->stop();
            }
            $conn->close();
        }
    }

    /** @return array{int, int, int} */
    private function seedActor(Connection $conn): array
    {
        $suffix = bin2hex(random_bytes(4));
        $conn->insert('sand_system_dept', ['name' => 'ai' . $suffix]);
        $deptId = (int) $conn->lastInsertId();
        $conn->insert('sand_system_role', ['name' => 'ai' . $suffix, 'code' => 'ai_' . $suffix, 'data_scope' => 'all']);
        $roleId = (int) $conn->lastInsertId();
        $conn->insert('sand_system_user', [
            'phone' => '19' . str_pad((string) random_int(100000000, 999999999), 9, '0', STR_PAD_LEFT),
            'nickname' => 'AI集成用户',
            'password_hash' => 'argon2id$test',
            'dept_id' => $deptId,
            'is_super' => 0,
            'status' => 1,
        ]);
        $actorId = (int) $conn->lastInsertId();
        $conn->insert('sand_system_user_role', ['user_id' => $actorId, 'role_id' => $roleId]);
        $conn->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => 'ai:tool:run']);

        return [$deptId, $roleId, $actorId];
    }

    private function intValue(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new \RuntimeException('数据库计数不是数字');
        }

        return (int) $value;
    }
}
