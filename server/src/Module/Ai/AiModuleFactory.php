<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Ai\AiRedactor;
use Sandadmin\Domain\Ai\AiToolRegistry;
use Sandadmin\Domain\Ai\AiToolSandbox;
use Sandadmin\Domain\Crypto\KeyProviderInterface;
use Sandadmin\Domain\Stream\StreamTicker;
use Sandadmin\Infra\Ai\DatabasePermissionProbe;
use Sandadmin\Infra\Ai\DatabaseToolAudit;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Infra\Http\CurlOutboundClient;
use Sandadmin\Infra\Http\OutboundAddressGate;
use Sandadmin\Infra\Id\SnowflakeGenerator;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Infra\Stream\WorkermanTicker;
use Sandadmin\Task\Clock;
use Sandadmin\Task\SystemClock;

/** SandAI 模块装配口；控制器与测试都从同一入口拿真实实现，不用假替身。 */
final readonly class AiModuleFactory
{
    public function __construct(
        private Connection $connection,
        public AiProviderService $providers,
        public AiConversationService $conversations,
        public AiToolSandbox $sandbox,
        public DatabasePermissionProbe $permissions,
        public OutboundAddressGate $gate,
        public Clock $clock,
        public SnowflakeGenerator $ids,
    ) {
    }

    public static function fromConnection(
        Connection $connection,
        ?KeyProviderInterface $keys = null,
        ?OutboundAddressGate $gate = null,
        ?SnowflakeGenerator $ids = null,
        ?Clock $clock = null,
    ): self {
        $clock ??= new SystemClock();
        $ids ??= SnowflakeRuntime::generator();
        $keys ??= EnvKeyProvider::fromEnv();
        $rawOutbound = function_exists('config') ? config('outbound') : null;
        $outbound = [];
        if (is_array($rawOutbound)) {
            foreach ($rawOutbound as $key => $value) {
                if (is_string($key)) {
                    $outbound[$key] = $value;
                }
            }
        }
        $gate ??= new OutboundAddressGate(self::parseStringList($outbound, 'allow_private_hosts'));
        $client = new CurlOutboundClient($outbound, $gate);
        $providers = new AiProviderService(new AiProviderRepository($connection, $clock), $keys, $ids, $client, $gate);
        $conversations = new AiConversationService(new AiConversationRepository($connection, $clock), $providers, $ids);
        $registry = new AiToolRegistry();
        AiBuiltinTools::register($registry, $connection);
        $permissions = new DatabasePermissionProbe($connection);
        $sandbox = new AiToolSandbox(
            $registry,
            $permissions,
            new AiRedactor(),
            null,
            new DatabaseToolAudit($connection, $ids, $clock),
        );

        return new self($connection, $providers, $conversations, $sandbox, $permissions, $gate, $clock, $ids);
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
