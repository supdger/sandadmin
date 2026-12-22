<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Ai;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Stream\StreamSupervisor;
use Sandadmin\Domain\Ai\AiAgentSpec;
use Sandadmin\Domain\Ai\AiToolContext;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\RequestContext;
use Sandadmin\Domain\Crypto\CryptoException;
use Sandadmin\Domain\Http\OutboundException;
use Sandadmin\Domain\Stream\BackpressurePolicy;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Http\OutboundAddressGate;
use Sandadmin\Infra\Stream\MemoryStreamMetrics;
use Sandadmin\Infra\Stream\SseStreamWriter;
use Sandadmin\Infra\Stream\StreamProfile;
use Sandadmin\Module\Ai\AiAdminController;
use Sandadmin\Module\Ai\AiModuleException;
use Sandadmin\Module\Ai\AiModuleFactory;
use Sandadmin\Module\Ai\AiStreamProbe;
use Sandadmin\Tests\Integration\Support\AiTestSchema;
use Sandadmin\Tests\Support\Ai\LocalHttpServer;
use Sandadmin\Tests\Support\Ai\SequenceIdSource;
use Sandadmin\Tests\Support\FixedClock;
use Sandadmin\Tests\Support\ManualTicker;
use support\Request;
use Webman\Context;
use Workerman\Connection\TcpConnection;
use Workerman\Events\Select;

/** SandAI 真实供应商、会话、SSE、A2UI、权限工具链路的真实双库集成验证。 */
final class AiRealtimeIntegrationTest extends TestCase
{
    public function testRealProviderConversationToolsAndSse(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            throw new \RuntimeException('integration 套件必须有 SAND_TEST_DB_URL');
        }
        $conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        $server = null;
        $cleanup = [];
        $taskPublicId = null;
        try {
            AiTestSchema::reset($conn);
            AiTestSchema::seedOrgs($conn, [1, 2]);
            $server = LocalHttpServer::start(dirname(__DIR__, 3) . '/Support/Ai/ai_realtime_test_server.php');
            $clock = new FixedClock();
            $ids = new SequenceIdSource(1);
            $keys = EnvKeyProvider::fromSpec('v1=' . base64_encode(str_repeat('k', 32)), '');
            $gate = new OutboundAddressGate(['127.0.0.1', 'localhost']);
            $factory = AiModuleFactory::fromConnection($conn, $keys, $gate, $ids, $clock);
            [$deptOne, $roleOne, $actorOne] = $this->seedActor($conn, [
                'ai:provider:index',
                'ai:provider:create',
                'ai:conversation:index',
                'ai:conversation:create',
                'ai:conversation:chat',
                'ai:health:index',
                'ai:audit:index',
                'ai:task:index',
                'ai:org:index',
            ]);
            [$deptTwo, $roleTwo, $actorTwo] = $this->seedActor($conn, []);
            [$deptThree, $roleThree, $actorMustChange] = $this->seedActor($conn, ['ai:provider:index'], true);
            $cleanup = [
                ['sand_system_user', $actorOne],
                ['sand_system_role', $roleOne],
                ['sand_system_dept', $deptOne],
                ['sand_system_user', $actorTwo],
                ['sand_system_role', $roleTwo],
                ['sand_system_dept', $deptTwo],
                ['sand_system_user', $actorMustChange],
                ['sand_system_role', $roleThree],
                ['sand_system_dept', $deptThree],
            ];

            $secret = 'sk-live-123456789abcd';
            $endpoint = $server->url;
            $provider = $factory->providers->create(1, $actorOne, [
                'name' => '本地 OpenAI',
                'driver' => 'openai',
                'endpoint' => $endpoint,
                'model' => 'test-model',
                'api_key' => $secret,
                'status' => 1,
            ]);
            self::assertSame('abcd', $provider['key_last4']);
            self::assertTrue($provider['has_key']);
            self::assertArrayNotHasKey('api_key', $provider);
            self::assertArrayNotHasKey('key_ciphertext', $provider);
            $storedSecret = $conn->fetchOne('SELECT key_ciphertext FROM sand_ai_provider WHERE id = :id', ['id' => (int) $provider['id']]);
            self::assertIsString($storedSecret);
            self::assertStringStartsWith('v1:', $storedSecret);
            self::assertStringNotContainsString($secret, $storedSecret);
            $config = $factory->providers->require((int) $provider['id'], 1);
            self::assertSame($secret, $factory->providers->secret($config));
            try {
                $keys->unwrapKey($storedSecret, 'ai-org-2');
                self::fail('密文不能被其他组织解开');
            } catch (CryptoException $error) {
                self::assertInstanceOf(CryptoException::class, $error);
            }
            $kept = $factory->providers->update(1, $actorOne, (int) $provider['id'], [
                'name' => '本地 OpenAI',
                'driver' => 'openai',
                'endpoint' => $endpoint,
                'model' => 'test-model',
                'version' => $provider['version'],
                'status' => 1,
            ]);
            self::assertSame('abcd', $kept['key_last4']);
            self::assertSame($secret, $factory->providers->secret($factory->providers->require((int) $provider['id'], 1)));
            $rotated = $factory->providers->update(1, $actorOne, (int) $provider['id'], [
                'name' => '本地 OpenAI',
                'driver' => 'openai',
                'endpoint' => $endpoint,
                'model' => 'test-model',
                'api_key' => 'sk-live-123456789efgh',
                'version' => $kept['version'],
                'status' => 1,
            ]);
            self::assertSame('efgh', $rotated['key_last4']);
            $disabled = $factory->providers->update(1, $actorOne, (int) $provider['id'], [
                'name' => '本地 OpenAI',
                'driver' => 'openai',
                'endpoint' => $endpoint,
                'model' => 'test-model',
                'api_key' => $secret,
                'version' => $rotated['version'],
                'status' => 2,
            ]);
            self::assertSame(2, $disabled['status']);
            $preserved = $factory->providers->update(1, $actorOne, (int) $provider['id'], [
                'name' => '本地 OpenAI',
                'driver' => 'openai',
                'endpoint' => $endpoint,
                'model' => 'test-model',
                'version' => $disabled['version'],
            ]);
            self::assertSame(2, $preserved['status'], '编辑未传状态时不能悄悄改回启用');
            $factory->providers->update(1, $actorOne, (int) $provider['id'], [
                'name' => '本地 OpenAI',
                'driver' => 'openai',
                'endpoint' => $endpoint,
                'model' => 'test-model',
                'api_key' => $secret,
                'version' => $preserved['version'],
                'status' => 1,
            ]);
            $currentVersion = $factory->providers->require((int) $provider['id'], 1)->version;
            try {
                $factory->providers->update(1, $actorOne, (int) $provider['id'], [
                    'name' => '本地 OpenAI',
                    'driver' => 'openai',
                    'endpoint' => $endpoint,
                    'model' => 'test-model',
                    'version' => 1,
                    'status' => 1,
                ]);
                self::fail('过期版本必须返回冲突');
            } catch (AiModuleException $error) {
                self::assertSame('STALE_VERSION', $error->errorCode);
            }
            try {
                $factory->providers->update(1, $actorOne, (int) $provider['id'], [
                    'name' => '本地 OpenAI',
                    'driver' => 'openai',
                    'endpoint' => 'http://127.0.0.1:1',
                    'model' => 'test-model',
                    'version' => $currentVersion,
                    'status' => 1,
                ]);
                self::fail('换上游地址时必须重新提交密钥');
            } catch (AiModuleException $error) {
                self::assertSame('VALIDATION_FAILED', $error->errorCode);
                self::assertArrayHasKey('api_key', $error->fields);
            }
            try {
                $factory->providers->create(1, $actorOne, [
                    'name' => '公网明文',
                    'driver' => 'openai',
                    'endpoint' => 'http://8.8.8.8',
                    'model' => 'test-model',
                    'api_key' => $secret,
                    'status' => 1,
                ]);
                self::fail('公网 HTTP 供应商必须拒绝');
            } catch (AiModuleException $error) {
                self::assertSame('VALIDATION_FAILED', $error->errorCode);
                self::assertArrayHasKey('endpoint', $error->fields);
            }
            $temporary = $factory->providers->create(1, $actorOne, [
                'name' => '删除后重建',
                'driver' => 'openai',
                'endpoint' => $endpoint,
                'model' => 'test-model',
                'api_key' => $secret,
                'status' => 1,
            ]);
            $factory->providers->delete(1, $actorOne, (int) $temporary['id']);
            $recreated = $factory->providers->create(1, $actorOne, [
                'name' => '删除后重建',
                'driver' => 'openai',
                'endpoint' => $endpoint,
                'model' => 'test-model',
                'api_key' => $secret,
                'status' => 1,
            ]);
            self::assertSame('删除后重建', $recreated['name']);
            $factory->providers->delete(1, $actorOne, (int) $recreated['id']);
            try {
                $factory->providers->require((int) $provider['id'], 2);
                self::fail('其他组织不能读取这个供应商');
            } catch (AiModuleException $error) {
                self::assertSame('NOT_FOUND', $error->errorCode);
            }
            $strictGate = new OutboundAddressGate();
            foreach (['http://127.0.0.1', 'http://169.254.169.254/latest/meta-data', 'http://[64:ff9b::169.254.169.254]/latest/meta-data'] as $forbiddenUrl) {
                try {
                    $strictGate->resolve($forbiddenUrl);
                    self::fail($forbiddenUrl . ' 必须被默认闸门拒绝');
                } catch (OutboundException $error) {
                    self::assertSame('ssrf', $error->kind());
                }
            }
            Context::reset();
            $contexts = new RequestContextStore();
            $controller = new AiAdminController($factory, $contexts);
            $contexts->set(new RequestContext(new AuthenticatedUser((string) $actorTwo, 1), 'req-ai-controller-denied'));
            $deniedResponse = $controller->providersIndex(self::httpRequest('GET', '/api/admin/v1/ai/providers'));
            self::assertSame(403, $deniedResponse->getStatusCode());
            $deniedBody = json_decode($deniedResponse->rawBody(), true);
            self::assertIsArray($deniedBody);
            self::assertSame('PERMISSION_DENIED', $deniedBody['code'] ?? null);
            $contexts->set(new RequestContext(new AuthenticatedUser((string) $actorMustChange, 1), 'req-ai-controller-must-change'));
            $mustChangeResponse = $controller->providersIndex(self::httpRequest('GET', '/api/admin/v1/ai/providers'));
            self::assertSame(403, $mustChangeResponse->getStatusCode());
            $mustChangeBody = json_decode($mustChangeResponse->rawBody(), true);
            self::assertIsArray($mustChangeBody);
            self::assertSame('PERMISSION_DENIED', $mustChangeBody['code'] ?? null);
            self::assertFalse($factory->permissions->inOrg(1, $actorMustChange));
            self::assertFalse($factory->permissions->hasPermission(1, $actorMustChange, 'ai:provider:index'));
            $contexts->set(new RequestContext(new AuthenticatedUser((string) $actorOne, 1), 'req-ai-controller-ok'));
            $listResponse = $controller->providersIndex(self::httpRequest('GET', '/api/admin/v1/ai/providers'));
            self::assertSame(200, $listResponse->getStatusCode());
            $listBody = json_decode($listResponse->rawBody(), true);
            self::assertIsArray($listBody);
            self::assertSame('OK', $listBody['code'] ?? null);
            self::assertIsArray($listBody['data'] ?? null);
            $listPayload = $listResponse->rawBody();
            self::assertStringNotContainsString($secret, $listPayload);
            self::assertStringNotContainsString('key_ciphertext', $listPayload);
            $optionsResponse = $controller->providerOptionsIndex(self::httpRequest('GET', '/api/admin/v1/ai/providers/enabled'));
            self::assertSame(200, $optionsResponse->getStatusCode());
            $optionsBody = json_decode($optionsResponse->rawBody(), true);
            self::assertIsArray($optionsBody);
            $optionPayload = $optionsBody['data'] ?? null;
            self::assertIsArray($optionPayload);
            $optionItems = $optionPayload['items'] ?? null;
            self::assertIsArray($optionItems);
            self::assertNotCount(0, $optionItems);
            $firstOption = $optionItems[0] ?? null;
            self::assertIsArray($firstOption);
            self::assertArrayNotHasKey('endpoint', $firstOption);
            self::assertArrayNotHasKey('key_last4', $firstOption);
            self::assertSame(1, $firstOption['status'] ?? null);
            Context::destroy();

            $probe = $factory->providers->test(1, (int) $provider['id']);
            self::assertTrue($probe['ok'], $probe['message']);
            self::assertGreaterThan(0, $probe['latency_ms']);
            try {
                $factory->providers->create(1, $actorOne, [
                    'name' => '内网地址',
                    'driver' => 'openai',
                    'endpoint' => 'http://10.0.0.1',
                    'model' => 'test-model',
                    'api_key' => $secret,
                    'status' => 1,
                ]);
                self::fail('私网地址必须在配置入口拦截');
            } catch (AiModuleException $error) {
                self::assertSame('VALIDATION_FAILED', $error->errorCode);
            }

            $conversation = $factory->conversations->create(1, $actorOne, [
                'provider_id' => $provider['id'],
                'title' => '系统诊断',
            ]);
            self::assertIsString($conversation['id']);
            $denied = $factory->sandbox->invoke(new AiToolContext(1, $actorTwo, 'req-denied'), 'system_health', []);
            self::assertSame('AI_TOOL_FORBIDDEN', $denied->errorCode);
            $direct = $factory->sandbox->invoke(new AiToolContext(1, $actorOne, 'req-direct'), 'system_health', []);
            self::assertTrue($direct->succeeded(), '有权限用户必须能执行只读健康工具');
            self::assertArrayHasKey('database_ok', $direct->output);
            self::assertSame('1.2.0', $direct->output['release_version']);
            self::assertGreaterThan(0, $direct->output['migration_count']);
            $taskPublicId = '11111111-2222-4333-8444-555555555555';
            $conn->insert('sand_system_task_run', [
                'public_id' => $taskPublicId,
                'type' => 'demo.ai_regression',
                'state' => 'running',
                'progress' => 20,
                'created_by' => $actorOne,
                'lease_expire_time' => gmdate('Y-m-d H:i:s', time() + 3600),
            ]);
            $previousTimezone = date_default_timezone_get();
            date_default_timezone_set('Asia/Shanghai');
            try {
                foreach (['audit_log_summary', 'task_queue_status', 'org_role_stats'] as $tool) {
                    $outcome = $factory->sandbox->invoke(new AiToolContext(1, $actorOne, 'req-' . $tool), $tool, []);
                    self::assertTrue($outcome->succeeded(), $tool . ' 必须真实执行且通过输出校验');
                    if ($tool === 'task_queue_status') {
                        self::assertSame(0, $outcome->output['expired_lease_count'], '未到期 UTC 租约不能因本地时区误判过期');
                        $items = $outcome->output['items'] ?? [];
                        self::assertIsArray($items);
                        $firstItem = $items[0] ?? [];
                        self::assertIsArray($firstItem);
                        self::assertSame($taskPublicId, $firstItem['id'] ?? null, '任务工具必须返回 public_id');
                    }
                }
            } finally {
                date_default_timezone_set($previousTimezone);
            }
            try {
                $factory->conversations->rename(1, $actorTwo, (int) $conversation['id'], ['title' => '越权改名']);
                self::fail('其他操作人不能改这个会话');
            } catch (AiModuleException $error) {
                self::assertSame('NOT_FOUND', $error->errorCode);
            }
            try {
                $factory->conversations->rename(2, $actorOne, (int) $conversation['id'], ['title' => '跨组织改名']);
                self::fail('其他组织不能改这个会话');
            } catch (AiModuleException $error) {
                self::assertSame('NOT_FOUND', $error->errorCode);
            }
            try {
                $factory->conversations->rename(1, $actorOne, (int) $conversation['id'], ['title' => '过期改名', 'version' => 99]);
                self::fail('过期会话版本必须返回冲突');
            } catch (AiModuleException $error) {
                self::assertSame('STALE_VERSION', $error->errorCode);
            }
            $factory->conversations->rename(1, $actorOne, (int) $conversation['id'], [
                'title' => '系统诊断已改名',
                'version' => $conversation['version'],
            ]);
            $renamedConversation = $factory->conversations->require(1, $actorOne, (int) $conversation['id']);
            self::assertSame('系统诊断已改名', $renamedConversation['title']);
            self::assertSame(2, $renamedConversation['version']);

            $retryConversation = $factory->conversations->create(1, $actorOne, [
                'provider_id' => $provider['id'],
                'title' => '幂等重试验证',
            ]);
            self::assertIsString($retryConversation['id']);
            $retryMessage = [
                'role' => 'user',
                'content' => '同一个问题',
                'request_id' => 'req-retry-first',
            ];
            $firstWrite = $factory->conversations->appendUserOnce(1, $actorOne, (int) $retryConversation['id'], $retryMessage, 'retry-key-1', str_repeat('a', 64));
            self::assertFalse($firstWrite['reused']);
            $generation = $firstWrite['generation'];
            self::assertNotNull($generation);
            $storedMessages = $factory->conversations->messages(1, $actorOne, (int) $retryConversation['id'], ['limit' => 10]);
            $userMessageId = $storedMessages['items'][0]['id'] ?? null;
            self::assertIsString($userMessageId);
            $firstAssistantId = $factory->conversations->appendWithTrace(1, $actorOne, (int) $retryConversation['id'], [
                'role' => 'assistant',
                'content' => '第一次回答',
                'request_id' => 'req-retry-first',
            ], $generation);
            $secondMessage = [...$retryMessage, 'request_id' => 'req-retry-second'];
            $retryWrite = $factory->conversations->appendUserOnce(1, $actorOne, (int) $retryConversation['id'], $secondMessage, 'retry-key-1', str_repeat('a', 64));
            self::assertTrue($retryWrite['reused']);
            self::assertSame([$userMessageId, (string) $firstAssistantId], $retryWrite['message_ids']);
            $secondAssistantId = $factory->conversations->appendWithTrace(1, $actorOne, (int) $retryConversation['id'], [
                'role' => 'assistant',
                'content' => '第二次回答',
                'request_id' => 'req-retry-second',
            ], $generation);
            $thirdMessage = [...$retryMessage, 'request_id' => 'req-retry-third'];
            $thirdWrite = $factory->conversations->appendUserOnce(1, $actorOne, (int) $retryConversation['id'], $thirdMessage, 'retry-key-1', str_repeat('a', 64));
            self::assertSame([$userMessageId, (string) $firstAssistantId, (string) $secondAssistantId], $thirdWrite['message_ids']);
            $retryMessages = $factory->conversations->messages(1, $actorOne, (int) $retryConversation['id'], ['limit' => 10]);
            $userMessages = array_values(array_filter($retryMessages['items'], static fn (array $item): bool => ($item['role'] ?? '') === 'user'));
            self::assertCount(1, $userMessages, '相同幂等键重试不能重复保存用户提问');
            try {
                $factory->conversations->appendUserOnce(1, $actorOne, (int) $retryConversation['id'], $retryMessage, 'retry-key-1', str_repeat('b', 64));
                self::fail('相同幂等键配不同内容必须返回冲突');
            } catch (AiModuleException $error) {
                self::assertSame('IDEMPOTENCY_KEY_REUSED', $error->errorCode);
            }

            [$frames, $activeAfter] = $this->runStream($factory, $conn, (int) $conversation['id'], $actorOne, '请查询系统健康');
            self::assertStringContainsString('event: tool_start', $frames);
            self::assertStringContainsString('event: tool_result', $frames);
            self::assertStringContainsString('event: a2ui', $frames);
            self::assertStringContainsString('system_health', $frames);
            self::assertStringContainsString('event: done', $frames);
            self::assertStringContainsString('根据工具结果，系统运行健康。', $frames);
            self::assertStringNotContainsString($secret, $frames);
            self::assertSame(0, $activeAfter);
            $anthropicProvider = $factory->providers->create(1, $actorOne, [
                'name' => '本地 Anthropic',
                'driver' => 'anthropic',
                'endpoint' => $endpoint,
                'model' => 'claude-test',
                'api_key' => 'anthropic-123456789wxyz',
                'status' => 1,
            ]);
            self::assertTrue($factory->providers->test(1, (int) $anthropicProvider['id'])['ok']);
            $anthropicConversation = $factory->conversations->create(1, $actorOne, [
                'provider_id' => $anthropicProvider['id'],
                'title' => 'Anthropic 验证',
            ]);
            self::assertIsString($anthropicConversation['id']);
            [$anthropicFrames] = $this->runStream($factory, $conn, (int) $anthropicConversation['id'], $actorOne, '请查询系统健康');
            self::assertStringContainsString('event: delta', $anthropicFrames);
            self::assertStringContainsString('根据工具结果，系统运行健康。', $anthropicFrames);
            self::assertStringContainsString('event: done', $anthropicFrames);

            [$rateFrames, $rateActive] = $this->runStream($factory, $conn, (int) $conversation['id'], $actorOne, '触发限流');
            self::assertStringContainsString('event: error', $rateFrames);
            self::assertStringContainsString('rate_limited', $rateFrames);
            self::assertStringContainsString('event: done', $rateFrames);
            self::assertSame(0, $rateActive, '上游限流后必须释放流式资源');

            [$missingFrames, $missingActive] = $this->runStream($factory, $conn, (int) $conversation['id'], $actorOne, '缺少结束标记');
            self::assertStringContainsString('event: error', $missingFrames);
            self::assertStringContainsString('完整结束标记', $missingFrames);
            self::assertSame(0, $missingActive, '缺少上游结束标记时必须按失败释放资源');
            [$oversizeFrames, $oversizeActive] = $this->runStream($factory, $conn, (int) $conversation['id'], $actorOne, '超大事件');
            self::assertStringContainsString('event: error', $oversizeFrames);
            self::assertStringContainsString('上游单条事件过大', $oversizeFrames);
            self::assertSame(0, $oversizeActive, '上游事件超限时必须中止并释放资源');

            $disconnectConversation = $factory->conversations->create(1, $actorOne, [
                'provider_id' => $provider['id'],
                'title' => '断连验证',
            ]);
            self::assertIsString($disconnectConversation['id']);
            [$disconnectPeer, $disconnectTicker, $disconnectSupervisor, $disconnectSession, $disconnectConnection] = $this->openStream(
                $factory,
                $conn,
                (int) $disconnectConversation['id'],
                $actorOne,
                '请查询系统健康',
            );
            $close = $disconnectConnection->onClose;
            self::assertInstanceOf(\Closure::class, $close);
            $close($disconnectConnection);
            self::assertTrue($disconnectSession->isClosed(), '客户端断开必须立刻关流');
            $disconnectTicker->advance(1.0);
            self::assertSame(0, $disconnectSupervisor->activeCount(), '客户端断开后必须撤出流式账本');
            fclose($disconnectPeer);

            $partialConversation = $factory->conversations->create(1, $actorOne, [
                'provider_id' => $provider['id'],
                'title' => '中途停止验证',
            ]);
            self::assertIsString($partialConversation['id']);
            [$partialPeer, $partialTicker, $partialSupervisor, $partialSession, $partialConnection] = $this->openStream(
                $factory,
                $conn,
                (int) $partialConversation['id'],
                $actorOne,
                '中途停止',
            );
            $partialFrames = '';
            for ($round = 0; $round < 100 && !str_contains($partialFrames, 'event: delta'); $round++) {
                usleep(10000);
                $partialTicker->advance(0.05);
                while (true) {
                    $chunk = fread($partialPeer, 8192);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $partialFrames .= $chunk;
                }
            }
            self::assertStringContainsString('event: delta', $partialFrames, '先收到半截回答再模拟客户端断开');
            $close = $partialConnection->onClose;
            self::assertInstanceOf(\Closure::class, $close);
            $close($partialConnection);
            self::assertTrue($partialSession->isClosed());
            $partialTicker->advance(1.0);
            self::assertSame(0, $partialSupervisor->activeCount());
            fclose($partialPeer);
            $partialMessages = $factory->conversations->messages(1, $actorOne, (int) $partialConversation['id'], ['limit' => 10]);
            $partialAssistant = null;
            foreach ($partialMessages['items'] as $item) {
                if ($item['role'] === 'assistant') {
                    $partialAssistant = $item;
                }
            }
            self::assertIsArray($partialAssistant, '客户端断开时已收到的半截回答必须留在历史里');
            self::assertSame('你好', $partialAssistant['content']);

            $messages = $factory->conversations->messages(1, $actorOne, (int) $conversation['id'], ['limit' => 10]);
            self::assertCount(8, $messages['items']);
            $assistant = null;
            $user = null;
            foreach ($messages['items'] as $item) {
                if ($item['role'] === 'assistant') {
                    $assistant = $item;
                }
                if ($item['role'] === 'user') {
                    $user = $item;
                }
            }
            self::assertIsArray($assistant);
            self::assertIsArray($user);
            self::assertSame('请查询系统健康', $user['content']);
            self::assertSame('根据工具结果，系统运行健康。', $assistant['content']);
            self::assertSame(34, $assistant['prompt_tokens']);
            self::assertSame(12, $assistant['completion_tokens']);
            self::assertIsString($assistant['id']);
            $auditCount = $conn->fetchOne('SELECT COUNT(*) FROM sand_ai_tool_audit');
            self::assertSame(7, is_numeric($auditCount) ? (int) $auditCount : -1, '拒绝、直连、三个只读工具与两次对话工具各留一条审计');
        } finally {
            if (is_string($taskPublicId)) {
                $conn->delete('sand_system_task_run', ['public_id' => $taskPublicId]);
            }
            foreach ($cleanup as $pair) {
                [$table, $id] = $pair;
                if ($id > 0) {
                    $conn->delete($table, ['id' => $id]);
                }
            }
            AiTestSchema::reset($conn);
            if ($server instanceof LocalHttpServer) {
                $server->stop();
            }
            $conn->close();
        }
    }

    /** @return array{string, int} */
    private function runStream(AiModuleFactory $factory, Connection $conn, int $conversationId, int $actorId, string $message): array
    {
        [$peer, $ticker, $supervisor, $session] = $this->openStream($factory, $conn, $conversationId, $actorId, $message);
        $pair = [null, $peer];
        $frames = '';
        for ($round = 0; $round < 500 && !$session->isClosed(); $round++) {
            usleep(10000);
            $ticker->advance(0.05);
            while (true) {
                $chunk = fread($pair[1], 8192);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $frames .= $chunk;
            }
        }
        while (true) {
            $chunk = fread($pair[1], 8192);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $frames .= $chunk;
        }
        fclose($pair[1]);
        self::assertTrue($session->isClosed(), '上游完成后 SSE 必须优雅收尾');

        return [$frames, $supervisor->activeCount()];
    }

    /** @return array{resource, ManualTicker, StreamSupervisor, \Sandadmin\Application\Stream\StreamSession, TcpConnection} */
    private function openStream(AiModuleFactory $factory, Connection $conn, int $conversationId, int $actorId, string $message): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        $connection = new TcpConnection(new Select(), $pair[0]);
        stream_set_blocking($pair[1], false);
        $ticker = new ManualTicker();
        $metrics = new MemoryStreamMetrics();
        $profile = new StreamProfile('ai_stream', 4, 30, 120, 15, 30, BackpressurePolicy::Pause, 0, 0);
        $supervisor = new StreamSupervisor($profile, $ticker, $metrics);
        $writer = new SseStreamWriter($connection, $profile->backpressure(), $metrics);
        $session = $supervisor->open((string) $actorId, 1, $writer, new AiStreamProbe($conn));
        $session->start();
        $conversation = $factory->conversations->require(1, $actorId, $conversationId);
        $providerValue = $conversation['provider_id'] ?? null;
        self::assertIsString($providerValue);
        $provider = $factory->providers->require((int) $providerValue, 1);
        $factory->streams($ticker)->start(
            $session,
            $provider,
            $factory->providers->secret($provider),
            [],
            $message,
            $conversationId,
            1,
            $actorId,
            'req-stream-integration',
            $factory->chatPlan(AiAgentSpec::DEFAULT_KEY, $provider, 1, $actorId),
        );

        return [$pair[1], $ticker, $supervisor, $session, $connection];
    }


    private static function httpRequest(string $method, string $path, string $body = ''): Request
    {
        $headers = 'Host: example.test\r\nContent-Type: application/json\r\nContent-Length: ' . strlen($body) . "\r\n\r\n";

        return new Request($method . ' ' . $path . ' HTTP/1.1\r\n' . $headers . $body);
    }

    /**
     * @param list<string> $permissions
     *
     * @return array{int, int, int}
     */
    private function seedActor(Connection $conn, array $permissions, bool $mustChangePassword = false): array
    {
        $suffix = bin2hex(random_bytes(4));
        $conn->insert('sand_system_dept', ['name' => 'ai' . $suffix]);
        $deptId = (int) $conn->lastInsertId();
        $conn->insert('sand_system_role', ['name' => 'ai' . $suffix, 'code' => 'ai_' . $suffix, 'data_scope' => 'all']);
        $roleId = (int) $conn->lastInsertId();
        $conn->insert('sand_system_user', [
            'phone' => '19' . str_pad((string) random_int(100000000, 999999999), 9, '0', STR_PAD_LEFT),
            'nickname' => 'AI真实链路用户',
            'password_hash' => 'argon2id$test',
            'dept_id' => $deptId,
            'is_super' => 0,
            'status' => 1,
        ]);
        $actorId = (int) $conn->lastInsertId();
        if ($mustChangePassword) {
            $conn->executeStatement(
                "UPDATE sand_system_user SET must_change_password = true, must_change_reason = 'temp' WHERE id = :id",
                ['id' => $actorId],
            );
        }
        $conn->insert('sand_system_user_role', ['user_id' => $actorId, 'role_id' => $roleId]);
        foreach ($permissions as $permission) {
            $conn->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => $permission]);
        }

        return [$deptId, $roleId, $actorId];
    }
}
