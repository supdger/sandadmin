<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Ai;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Ai\AiAgentRegistry;
use Sandadmin\Domain\Ai\AiKnowledgeDocument;
use Sandadmin\Domain\Ai\AiKnowledgeRegistry;
use Sandadmin\Domain\Ai\AiRedactor;
use Sandadmin\Domain\Ai\AiToolContext;
use Sandadmin\Domain\Ai\AiToolRegistry;
use Sandadmin\Domain\Ai\AiToolSandbox;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\Authenticator;
use Sandadmin\Domain\Auth\RequestContext;
use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Domain\Exception\UnauthenticatedException;
use Sandadmin\Domain\Http\OutboundException;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Http\SessionPrincipalProvider;
use Sandadmin\Infra\Ai\DatabasePermissionProbe;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Infra\Http\OutboundAddressGate;
use Sandadmin\Infra\Http\SseUpstreamConnection;
use Sandadmin\Module\Ai\AiAdminController;
use Sandadmin\Module\Ai\AiBuiltinTools;
use Sandadmin\Module\Ai\AiConversationRepository;
use Sandadmin\Module\Ai\AiConversationService;
use Sandadmin\Module\Ai\AiExtensionCatalog;
use Sandadmin\Module\Ai\AiKnowledgeService;
use Sandadmin\Module\Ai\AiModuleException;
use Sandadmin\Module\Ai\AiModuleFactory;
use Sandadmin\Module\Ai\AiProviderRepository;
use Sandadmin\Module\Ai\AiProviderService;
use Sandadmin\Tests\Support\Ai\LvxuAiExtension;
use Sandadmin\Tests\Support\Ai\MemoryKnowledgeCatalog;
use Sandadmin\Tests\Support\Ai\MemoryKnowledgeProvider;
use Sandadmin\Tests\Support\Ai\MemoryToolAudit;
use Sandadmin\Tests\Support\Ai\SequenceIdSource;
use Sandadmin\Tests\Support\FixedClock;
use Sandadmin\Tests\Support\RecordingOutboundClient;
use support\Request;
use Webman\Context;

/**
 * SandAI PR #223 P1/P2 安全回归测试：
 * - [PR223-P1-01] 知识库 HTTP 检索与集合列表作用域越权 403、输出脱敏、审计落账、插件权限码自然识别
 * - [PR223-P1-02] AiAdminController 统一 PrincipalProvider 与 must_change_password=true 403 拦截
 * - [PR223-P1-03] NAT64 IPv6 64:ff9b::169.254.169.254 SSRF 拦截与运行期明文 HTTP 公网阻断
 */
final class AiSecurityRegressionTest extends TestCase
{
    protected function setUp(): void
    {
        Context::reset();
    }

    protected function tearDown(): void
    {
        Context::destroy();
    }

    public function testKnowledgeHttpScopeIsolationRedactionAuditAndPluginPermission(): void
    {
        $conn = $this->sqliteAuthConnection();
        $actorId = $this->seedSqliteActor($conn, false, [
            'ai:knowledge:index',
            'ai:knowledge:search',
            'lvxu:assistant:chat',
            'lvxu:case:index',
        ]);
        $unscopedId = $this->seedSqliteActor($conn, false, [
            'ai:knowledge:index',
            'ai:knowledge:search',
            'ai:conversation:chat',
        ]);
        $viewerId = $this->seedSqliteActor($conn, false, [
            'ai:knowledge:index',
            'lvxu:assistant:chat',
        ]);

        [$factory, $audit] = $this->factoryWithLvxuExtension($conn);
        $statute = $factory->knowledge->createCollection(1, 'lvxu:statute', 'civil_code', '民法典 13812345678 lawyer@example.com');
        $payroll = $factory->knowledge->createCollection(1, 'hr:payroll', 'salary', '薪资制度');
        $articleReceipt = $factory->knowledge->upsertDocument(1, $statute->id, new AiKnowledgeDocument(
            'art-1',
            '侵权责任',
            '当事人电话 13812345678 邮箱 lawyer@example.com 密钥 sk-live-secret9999 侵权责任条款。',
            '/lvxu/statute/art-1',
        ));
        $factory->knowledge->upsertDocument(1, $payroll->id, new AiKnowledgeDocument(
            'pay-1',
            '薪资机密',
            '侵权责任无关的绝密薪资表 13900001111',
            '/hr/payroll/pay-1',
        ));

        $contexts = new RequestContextStore();
        $controller = new AiAdminController($factory, $contexts, new SessionPrincipalProvider($conn, null, $contexts));

        // 1. 仅持有 lvxu:assistant:chat 的用户列举集合时，只能看到 lvxu:* 交集，经 AiRedactor 脱敏并落 ok 审计，严禁泄露 hr:payroll
        $contexts->set(new RequestContext(new AuthenticatedUser((string) $actorId, 1), 'req-collections-ok'));
        $collectionsRes = $controller->knowledgeCollectionsIndex($this->httpRequest('GET', '/api/admin/v1/ai/knowledge/collections'));
        self::assertSame(200, $collectionsRes->getStatusCode());
        $rawCollections = $collectionsRes->rawBody();
        self::assertStringNotContainsString('13812345678', $rawCollections, '集合列举返回中的手机号必须被 AiRedactor 脱敏');
        self::assertStringNotContainsString('lawyer@example.com', $rawCollections, '集合列举返回中的邮箱必须被 AiRedactor 脱敏');
        self::assertStringContainsString(AiRedactor::PLACEHOLDER, $rawCollections);
        $collectionsBody = $this->json($rawCollections);
        $data = $collectionsBody['data'] ?? null;
        self::assertIsArray($data);
        $items = $data['items'] ?? null;
        self::assertIsArray($items);
        self::assertCount(1, $items);
        $firstItem = $items[0] ?? null;
        self::assertIsArray($firstItem);
        self::assertSame('lvxu:statute', $firstItem['scope'] ?? null);
        self::assertSame((string) $statute->id, $firstItem['id'] ?? null, '雪花集合编号不能被当成身份证号脱敏');
        self::assertCount(1, $audit->events());
        self::assertSame('knowledge_collections', $audit->events()[0]->tool);
        self::assertSame('succeeded', $audit->events()[0]->state);

        // 2. 指定未授权作用域列举集合必须返回 403 PERMISSION_DENIED 且落拒绝审计
        $deniedColRes = $controller->knowledgeCollectionsIndex($this->httpRequest('GET', '/api/admin/v1/ai/knowledge/collections?scope=hr:payroll'));
        self::assertSame(403, $deniedColRes->getStatusCode());
        self::assertSame('PERMISSION_DENIED', $this->json($deniedColRes->rawBody())['code'] ?? null);
        self::assertCount(2, $audit->events());
        self::assertSame('knowledge_collections', $audit->events()[1]->tool);
        self::assertSame('rejected', $audit->events()[1]->state);
        self::assertSame('PERMISSION_DENIED', $audit->events()[1]->errorCode);

        // 3. 跨作用域 HTTP 检索 hr:payroll 必须返回 403 PERMISSION_DENIED 且落拒绝审计
        $deniedSearchRes = $controller->knowledgeSearch($this->httpRequest('POST', '/api/admin/v1/ai/knowledge/search', [
            'scope' => 'hr:payroll',
            'query' => '薪资',
        ]));
        self::assertSame(403, $deniedSearchRes->getStatusCode());
        self::assertSame('PERMISSION_DENIED', $this->json($deniedSearchRes->rawBody())['code'] ?? null);
        self::assertCount(3, $audit->events());
        self::assertSame('rejected', $audit->events()[2]->state);
        self::assertSame('PERMISSION_DENIED', $audit->events()[2]->errorCode);

        // 4. 合法作用域 lvxu:statute 检索成功，结果经 AiRedactor 脱敏并落 ok 审计
        $okSearchRes = $controller->knowledgeSearch($this->httpRequest('POST', '/api/admin/v1/ai/knowledge/search', [
            'scope' => 'lvxu:statute',
            'query' => '侵权责任',
        ]));
        self::assertSame(200, $okSearchRes->getStatusCode());
        $rawOk = $okSearchRes->rawBody();
        self::assertStringNotContainsString('13812345678', $rawOk, '手机号必须被 AiRedactor 脱敏');
        self::assertStringNotContainsString('lawyer@example.com', $rawOk, '邮箱必须被 AiRedactor 脱敏');
        self::assertStringNotContainsString('sk-live-secret9999', $rawOk, '密钥片段必须被 AiRedactor 脱敏');
        self::assertStringContainsString(AiRedactor::PLACEHOLDER, $rawOk);
        $okBody = $this->json($rawOk);
        $okPayload = $okBody['data'] ?? null;
        self::assertIsArray($okPayload);
        $hits = $okPayload['hits'] ?? null;
        self::assertIsArray($hits);
        $hit = $hits[0] ?? null;
        self::assertIsArray($hit);
        self::assertSame((string) $statute->id, $hit['collection_id'] ?? null, '检索命中的雪花集合编号必须保留');
        self::assertSame((string) $articleReceipt->documentId, $hit['document_id'] ?? null, '检索命中的雪花文档编号必须保留');
        self::assertCount(4, $audit->events());
        self::assertSame('succeeded', $audit->events()[3]->state);

        // 4b. 只有集合查看权、没有检索权的用户即使拿着切片编号，也不能读取切片原文
        $contexts->set(new RequestContext(new AuthenticatedUser((string) $viewerId, 1), 'req-chunk-viewer'));
        $viewerChunk = $controller->knowledgeChunksShow($this->httpRequest('GET', '/api/admin/v1/ai/knowledge/chunks/202612210000001001'), '202612210000001001');
        self::assertSame(403, $viewerChunk->getStatusCode());
        self::assertSame('PERMISSION_DENIED', $this->json($viewerChunk->rawBody())['code'] ?? null);
        self::assertCount(4, $audit->events(), '入口权限拦截发生在业务审计前，不应伪造知识库读取审计');

        // 5. 无任何获准知识库作用域的用户调用列举与检索一律 403 PERMISSION_DENIED 且均落拒绝审计
        $contexts->set(new RequestContext(new AuthenticatedUser((string) $unscopedId, 1), 'req-no-scope'));
        $noScopeCol = $controller->knowledgeCollectionsIndex($this->httpRequest('GET', '/api/admin/v1/ai/knowledge/collections'));
        self::assertSame(403, $noScopeCol->getStatusCode());
        self::assertSame('PERMISSION_DENIED', $this->json($noScopeCol->rawBody())['code'] ?? null);
        self::assertCount(5, $audit->events());
        self::assertSame('knowledge_collections', $audit->events()[4]->tool);
        self::assertSame('rejected', $audit->events()[4]->state);
        $noScopeSearch = $controller->knowledgeSearch($this->httpRequest('POST', '/api/admin/v1/ai/knowledge/search', [
            'scope' => 'lvxu:statute',
            'query' => '侵权',
        ]));
        self::assertSame(403, $noScopeSearch->getStatusCode());
        self::assertSame('PERMISSION_DENIED', $this->json($noScopeSearch->rawBody())['code'] ?? null);
        self::assertCount(6, $audit->events());
        self::assertSame('rejected', $audit->events()[5]->state);

        // 6. 插件通过 AiExtension 注册的领域权限码（lvxu:case:index）能被 DatabasePermissionProbe 自然识别
        $toolOutcome = $factory->sandbox->invoke(
            new AiToolContext(1, $actorId, 'req-lvxu-tool', 'lvxu.case_assistant', ['lvxu:statute', 'lvxu:case']),
            'lvxu_case_lookup',
            ['case_no' => '2026-001'],
        );
        self::assertTrue($toolOutcome->succeeded(), '插件权限码 lvxu:case:index 必须无需修改宿主即被 SandAI 权限探针识别');
        self::assertSame(AiRedactor::PLACEHOLDER, $toolOutcome->output['party_name'] ?? null);
        self::assertSame(AiRedactor::PLACEHOLDER, $toolOutcome->output['client_phone'] ?? null);
    }

    public function testMustChangePasswordBlockedInControllerAndPermissionProbe(): void
    {
        $conn = $this->sqliteAuthConnection();
        $blockedId = $this->seedSqliteActor($conn, true, [
            'ai:provider:index',
            'ai:conversation:chat',
            'ai:knowledge:index',
            'ai:knowledge:search',
            'lvxu:assistant:chat',
            'lvxu:case:index',
        ]);
        [$factory] = $this->factoryWithLvxuExtension($conn);
        $contexts = new RequestContextStore();
        $controller = new AiAdminController($factory, $contexts, new SessionPrincipalProvider($conn, null, $contexts));

        // HTTP 入口：must_change_password = true 调用普通 AI 接口与流式接口一律 403
        $contexts->set(new RequestContext(new AuthenticatedUser((string) $blockedId, 1), 'req-must-change'));
        $providersRes = $controller->providersIndex($this->httpRequest('GET', '/api/admin/v1/ai/providers'));
        self::assertSame(403, $providersRes->getStatusCode());
        self::assertSame('PERMISSION_DENIED', $this->json($providersRes->rawBody())['code'] ?? null);

        $streamRes = $controller->conversationsStream($this->httpRequest('POST', '/api/admin/v1/ai/conversations/stream', [
            'conversation_id' => '1',
            'message' => 'hello',
        ]));
        self::assertSame(403, $streamRes->getStatusCode());
        self::assertSame('PERMISSION_DENIED', $this->json($streamRes->rawBody())['code'] ?? null);

        // 非 HTTP 入口：DatabasePermissionProbe 直接拦截 must_change_password = true
        $probe = new DatabasePermissionProbe($conn);
        self::assertFalse($probe->inOrg(1, $blockedId));
        self::assertFalse($probe->hasPermission(1, $blockedId, 'ai:provider:index'));
        self::assertFalse($probe->hasPermission(1, $blockedId, 'lvxu:case:index'));
    }

    public function testControllerAuthenticatesFromSessionCookieWithoutPrepopulatedContext(): void
    {
        $conn = $this->sqliteAuthConnection();
        $normalActorId = $this->seedSqliteActor($conn, false, ['ai:provider:index']);
        $blockedId = $this->seedSqliteActor($conn, true, ['ai:provider:index']);
        [$factory] = $this->factoryWithLvxuExtension($conn);
        $contexts = new RequestContextStore();
        $authenticator = new class ($normalActorId, $blockedId) implements Authenticator {
            public function __construct(private readonly int $normalId, private readonly int $mustChangeId)
            {
            }

            public function authenticate(string $token): AuthenticatedUser
            {
                return match ($token) {
                    'tok-normal' => new AuthenticatedUser((string) $this->normalId, 7),
                    'tok-must-change' => new AuthenticatedUser((string) $this->mustChangeId, 3),
                    default => throw new UnauthenticatedException('invalid token'),
                };
            }
        };
        $controller = new AiAdminController($factory, $contexts, new SessionPrincipalProvider($conn, $authenticator, $contexts));

        // 1. 无 Cookie 且无预填 RequestContext 时返回 401
        Context::reset();
        $unauth = $controller->providersIndex($this->httpRequest('GET', '/api/admin/v1/ai/providers'));
        self::assertSame(401, $unauth->getStatusCode());
        self::assertSame('UNAUTHENTICATED', $this->json($unauth->rawBody())['code'] ?? null);

        // 2. 仅凭会话 Cookie（模拟未挂 AuthMiddleware 的真实 Webman 链路）可完成鉴权并回填 authzVersion
        Context::reset();
        $ok = $controller->providersIndex($this->httpRequest('GET', '/api/admin/v1/ai/providers', null, SessionCookie::NAME . '=tok-normal'));
        self::assertSame(200, $ok->getStatusCode());
        self::assertSame(7, $contexts->get()?->user?->authzVersion);

        // 3. 仅凭会话 Cookie 且 must_change_password=true 必须返回 403
        Context::reset();
        $blocked = $controller->providersIndex($this->httpRequest('GET', '/api/admin/v1/ai/providers', null, SessionCookie::NAME . '=tok-must-change'));
        self::assertSame(403, $blocked->getStatusCode());
        self::assertSame('PERMISSION_DENIED', $this->json($blocked->rawBody())['code'] ?? null);
    }

    public function testNat64SsrfAndRuntimePlainHttpPublicDriftBlocked(): void
    {
        $conn = $this->sqliteAuthConnection();
        $clock = new FixedClock();
        $ids = new SequenceIdSource(1);
        $keys = EnvKeyProvider::fromSpec('v1=' . base64_encode(str_repeat('k', 32)), '');
        $recordingClient = new RecordingOutboundClient(200, '{"data":[]}');
        $defaultGate = new OutboundAddressGate();
        $service = new AiProviderService(new AiProviderRepository($conn, $clock), $keys, $ids, $recordingClient, $defaultGate);

        // 1. NAT64 IPv6 (64:ff9b::169.254.169.254) 在供应商配置入口必须被阻断（http 与 https 均阻断）
        foreach (['http://[64:ff9b::169.254.169.254]', 'https://[64:ff9b::169.254.169.254]'] as $nat64Url) {
            try {
                $service->create(1, 1, [
                    'name' => 'NAT64恶意',
                    'driver' => 'openai',
                    'endpoint' => $nat64Url,
                    'model' => 'gpt-test',
                    'api_key' => 'sk-test-1234567890',
                    'status' => 1,
                ]);
                self::fail('NAT64 地址必须被供应商入口拦截：' . $nat64Url);
            } catch (AiModuleException $error) {
                self::assertSame('VALIDATION_FAILED', $error->errorCode);
                self::assertArrayHasKey('endpoint', $error->fields);
            }
        }

        // 2. 运行期 DNS 漂移：白名单内网域名后续解析到公网 IP，http:// 探测与 SSE 建连均须阻断
        $resolvedIps = ['10.0.0.8'];
        $driftingGate = new OutboundAddressGate(
            ['internal.ai.local'],
            static function (string $host) use (&$resolvedIps): array {
                return $host === 'internal.ai.local' ? $resolvedIps : [];
            },
        );
        $driftingService = new AiProviderService(new AiProviderRepository($conn, $clock), $keys, $ids, $recordingClient, $driftingGate);
        $created = $driftingService->create(1, 1, [
            'name' => '内网漂移测试',
            'driver' => 'openai',
            'endpoint' => 'http://internal.ai.local:8080',
            'model' => 'gpt-test',
            'api_key' => 'sk-test-1234567890',
            'status' => 1,
        ]);

        // DNS 漂移到公网 IP 8.8.8.8
        $resolvedIps = ['8.8.8.8'];
        $probe = $driftingService->test(1, (int) $created['id']);
        self::assertFalse($probe['ok'], '明文 HTTP 漂移到公网 IP 时 test() 必须阻断');
        self::assertSame(0, $probe['status']);
        self::assertCount(0, $recordingClient->requests(), '被运行期门禁阻断时不得向外发出任何 HTTP 请求');

        try {
            new SseUpstreamConnection(
                'http://internal.ai.local:8080/v1/chat/completions',
                'POST',
                ['authorization' => 'Bearer sk-test-1234567890'],
                '{}',
                $driftingGate,
                static function (): void {
                },
                static function (): void {
                },
                static function (): void {
                },
            );
            self::fail('明文 HTTP 漂移到公网 IP 时 SseUpstreamConnection 必须阻断');
        } catch (OutboundException $error) {
            self::assertSame('ssrf', $error->kind());
        }
    }

    /** @return array{AiModuleFactory, MemoryToolAudit} */
    private function factoryWithLvxuExtension(Connection $conn): array
    {
        $clock = new FixedClock();
        $ids = new SequenceIdSource(1);
        $keys = EnvKeyProvider::fromSpec('v1=' . base64_encode(str_repeat('k', 32)), '');
        $gate = new OutboundAddressGate(['127.0.0.1']);
        $providers = new AiProviderService(new AiProviderRepository($conn, $clock), $keys, $ids, new RecordingOutboundClient(200, '{"data":[]}'), $gate);
        $conversations = new AiConversationService(new AiConversationRepository($conn, $clock), $providers, $ids);
        $engines = new AiKnowledgeRegistry();
        $engines->register(new MemoryKnowledgeProvider('database', 1.0, 202612210000001000));
        $knowledge = new AiKnowledgeService(new MemoryKnowledgeCatalog(202612210000000000), $engines);
        $tools = new AiToolRegistry();
        AiBuiltinTools::register($tools, $conn, $knowledge);
        $agents = new AiAgentRegistry($tools);
        $agents->register(AiBuiltinTools::defaultAgent());
        (new AiExtensionCatalog([new LvxuAiExtension()]))->apply($tools, $agents, $engines);
        $permissions = new DatabasePermissionProbe($conn);
        $redactor = new AiRedactor();
        $audit = new MemoryToolAudit();
        $sandbox = new AiToolSandbox($tools, $permissions, $redactor, null, $audit);

        return [
            new AiModuleFactory($conn, $providers, $conversations, $sandbox, $permissions, $gate, $clock, $ids, $tools, $agents, $knowledge, $redactor, $audit),
            $audit,
        ];
    }

    private function sqliteAuthConnection(): Connection
    {
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $conn->executeStatement('CREATE TABLE sand_system_user (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nickname TEXT NOT NULL DEFAULT "",
            dept_id INTEGER NULL,
            is_super INTEGER NOT NULL DEFAULT 0,
            status INTEGER NOT NULL DEFAULT 1,
            must_change_password INTEGER NOT NULL DEFAULT 0,
            delete_time TEXT NULL
        )');
        $conn->executeStatement('CREATE TABLE sand_system_role (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            status INTEGER NOT NULL DEFAULT 1
        )');
        $conn->executeStatement('CREATE TABLE sand_system_user_role (
            user_id INTEGER NOT NULL,
            role_id INTEGER NOT NULL
        )');
        $conn->executeStatement('CREATE TABLE sand_system_role_permission (
            role_id INTEGER NOT NULL,
            permission_code TEXT NOT NULL
        )');
        $conn->executeStatement('CREATE TABLE sand_ai_provider (
            id INTEGER PRIMARY KEY,
            org_id INTEGER NOT NULL,
            name TEXT NOT NULL,
            driver TEXT NOT NULL,
            endpoint TEXT NOT NULL,
            model TEXT NOT NULL,
            key_ciphertext TEXT NOT NULL,
            key_last4 TEXT NOT NULL,
            status INTEGER NOT NULL DEFAULT 1,
            version INTEGER NOT NULL DEFAULT 1,
            created_by INTEGER NULL,
            updated_by INTEGER NULL,
            create_time TEXT NOT NULL,
            update_time TEXT NOT NULL,
            delete_time TEXT NULL
        )');

        return $conn;
    }

    /** @param list<string> $permissions */
    private function seedSqliteActor(Connection $conn, bool $mustChangePassword, array $permissions): int
    {
        $conn->insert('sand_system_user', [
            'nickname' => '测试账号',
            'dept_id' => 1,
            'is_super' => 0,
            'status' => 1,
            'must_change_password' => $mustChangePassword ? 1 : 0,
        ]);
        $userId = (int) $conn->lastInsertId();
        $conn->insert('sand_system_role', ['status' => 1]);
        $roleId = (int) $conn->lastInsertId();
        $conn->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $roleId]);
        foreach ($permissions as $permission) {
            $conn->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => $permission]);
        }

        return $userId;
    }

    /** @param array<string, mixed>|null $payload */
    private function httpRequest(string $method, string $path, ?array $payload = null, ?string $cookie = null): Request
    {
        $body = $payload === null ? '' : (json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
        $headers = "Host: example.test\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\n";
        if ($cookie !== null) {
            $headers .= 'Cookie: ' . $cookie . "\r\n";
        }
        $headers .= "\r\n";

        return new Request($method . ' ' . $path . " HTTP/1.1\r\n" . $headers . $body);
    }

    /** @return array<string, mixed> */
    private function json(string $raw): array
    {
        $decoded = json_decode($raw, true);
        self::assertIsArray($decoded);
        $out = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }
}
