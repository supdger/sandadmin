<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Doctrine\DBAL\Connection;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\Ai\AiAgentRegistry;
use Sandadmin\Domain\Ai\AiAgentSpec;
use Sandadmin\Domain\Ai\AiIdSource;
use Sandadmin\Domain\Ai\AiKnowledgeRegistry;
use Sandadmin\Domain\Ai\AiPermissionProbe;
use Sandadmin\Domain\Ai\AiRedactor;
use Sandadmin\Domain\Ai\AiToolAudit;
use Sandadmin\Domain\Ai\AiToolRegistry;
use Sandadmin\Domain\Ai\AiToolSandbox;
use Sandadmin\Domain\Crypto\KeyProviderInterface;
use Sandadmin\Domain\Stream\StreamTicker;
use Sandadmin\Infra\Ai\DatabaseKnowledgeCatalog;
use Sandadmin\Infra\Ai\DatabaseKnowledgeProvider;
use Sandadmin\Infra\Ai\DatabasePermissionProbe;
use Sandadmin\Infra\Ai\DatabaseToolAudit;
use Sandadmin\Infra\Ai\SnowflakeIdSource;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Infra\Http\CurlOutboundClient;
use Sandadmin\Infra\Idempotency\ConnectionIdempotencyStore;
use Sandadmin\Infra\Http\OutboundAddressGate;
use Sandadmin\Infra\Stream\WorkermanTicker;
use Sandadmin\Task\Clock;
use Sandadmin\Task\SystemClock;

/**
 * SandAI 模块装配口；控制器、业务插件与测试都从同一入口拿真实实现，不用假替身。
 * 登记顺序固定：宿主内置工具与默认 Agent → database 检索引擎 → 插件扩展；插件不能覆盖宿主条目。
 * 业务插件在 HTTP 之外（导入任务、命令行）接入知识库也走这里：
 *   AiModuleFactory::fromConnection($connection)->knowledge->upsertDocument(...)
 */
final readonly class AiModuleFactory
{
    public function __construct(
        private Connection $connection,
        public AiProviderService $providers,
        public AiConversationService $conversations,
        public AiToolSandbox $sandbox,
        public AiPermissionProbe $permissions,
        public OutboundAddressGate $gate,
        public Clock $clock,
        public AiIdSource $ids,
        public AiToolRegistry $tools,
        public AiAgentRegistry $agents,
        public AiKnowledgeService $knowledge,
        public AiRedactor $redactor,
        public AiToolAudit $toolAudit,
    ) {
    }

    public function connection(): Connection
    {
        return $this->connection;
    }

    public static function fromConnection(
        Connection $connection,
        ?KeyProviderInterface $keys = null,
        ?OutboundAddressGate $gate = null,
        ?AiIdSource $ids = null,
        ?Clock $clock = null,
        ?AiExtensionCatalog $extensions = null,
    ): self {
        $clock ??= new SystemClock();
        $ids ??= new SnowflakeIdSource();
        $keys ??= EnvKeyProvider::fromEnv();
        $rawOutbound = function_exists('config') ? config('plugin.sandadmin.outbound') : null;
        $outbound = [];
        if (is_array($rawOutbound)) {
            foreach ($rawOutbound as $key => $value) {
                if (is_string($key)) {
                    $outbound[$key] = $value;
                }
            }
        }
        // 环境变量代理会绕过 DNS 钉住与 SSRF 闸门；未显式配置代理时 SandAI 出站一律直连。
        if (!is_string($outbound['proxy'] ?? null)) {
            $outbound['proxy'] = '';
        }
        $gate ??= new OutboundAddressGate(self::parseStringList($outbound, 'allow_private_hosts'));
        $client = new CurlOutboundClient($outbound, $gate, publicHttpAllowed: false);
        $providers = new AiProviderService(new AiProviderRepository($connection, $clock), $keys, $ids, $client, $gate);
        $conversations = new AiConversationService(new AiConversationRepository($connection, $clock), $providers, $ids, new ConnectionIdempotencyStore($connection));
        $engines = new AiKnowledgeRegistry();
        $engines->register(new DatabaseKnowledgeProvider($connection, $ids, $clock));
        $knowledge = new AiKnowledgeService(new DatabaseKnowledgeCatalog($connection, $ids, $clock), $engines);
        $registry = new AiToolRegistry();
        AiBuiltinTools::register($registry, $connection, $knowledge);
        $agents = new AiAgentRegistry($registry);
        $agents->register(AiBuiltinTools::defaultAgent());
        ($extensions ?? AiExtensionCatalog::fromContainer())->apply($registry, $agents, $engines);
        $permissions = new DatabasePermissionProbe($connection);
        $redactor = new AiRedactor();
        $toolAudit = new DatabaseToolAudit($connection, $ids, $clock);
        $sandbox = new AiToolSandbox(
            $registry,
            $permissions,
            $redactor,
            null,
            $toolAudit,
        );

        return new self($connection, $providers, $conversations, $sandbox, $permissions, $gate, $clock, $ids, $registry, $agents, $knowledge, $redactor, $toolAudit);
    }

    /**
     * 操作人可用的 Agent：Agent 自身权限码必须命中；插件下线后其 Agent 自然消失。
     *
     * @return list<AiAgentSpec>
     */
    public function usableAgents(int $orgId, int $actorId): array
    {
        $usable = [];
        foreach ($this->agents->all() as $agent) {
            if ($this->permissions->hasPermission($orgId, $actorId, $agent->permission)) {
                $usable[] = $agent;
            }
        }

        return $usable;
    }

    /** 解析会话绑定的 Agent 并按操作人权限裁剪工具清单；Agent 不存在或无权使用时拒绝。 */
    public function chatPlan(string $agentKey, AiProviderConfig $provider, int $orgId, int $actorId): AiChatPlan
    {
        $agent = $this->agents->get($agentKey);
        if (!$agent instanceof AiAgentSpec) {
            throw AiModuleException::invalid(['agent_key' => [ErrorText::detail('ai_agent_not_found')]]);
        }
        if (!$this->permissions->hasPermission($orgId, $actorId, $agent->permission)) {
            throw AiModuleException::denied();
        }
        $tools = [];
        foreach ($this->tools->specs($agent->tools) as $tool) {
            if ($tool->allowsOrg($orgId) && $this->permissions->hasPermission($orgId, $actorId, $tool->permission)) {
                $tools[] = $tool;
            }
        }

        return new AiChatPlan($agent, $tools, $agent->model ?? $provider->model);
    }

    public function streamProbe(): AiStreamProbe
    {
        return new AiStreamProbe($this->connection);
    }

    public function streams(?StreamTicker $ticker = null): AiStreamService
    {
        return new AiStreamService(
            $this->conversations,
            $this->sandbox,
            new A2UiCardFactory(new A2UiValidator()),
            $this->gate,
            $ticker ?? new WorkermanTicker(),
        );
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return list<string>
     */
    private static function parseStringList(array $config, string $key): array
    {
        $value = $config[$key] ?? null;
        if (is_string($value)) {
            $value = explode(',', $value);
        }
        if (!is_array($value)) {
            return [];
        }
        $list = [];
        foreach ($value as $item) {
            if (is_string($item) && trim($item) !== '') {
                $list[] = trim($item);
            }
        }

        return $list;
    }
}
