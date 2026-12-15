<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\bootstrap;

use Sandadmin\Infra\Id\HttpIdWindowWitness;
use Sandadmin\Infra\Id\IdWorkerHooks;
use Sandadmin\Infra\Id\IdNodeCommand;
use Sandadmin\Infra\Id\IdNodeStoreFactory;
use Sandadmin\Infra\Id\LeasedSnowflake;
use Sandadmin\Infra\Id\SnowflakeConfig;
use Sandadmin\Infra\Id\SnowflakeConfigException;
use Sandadmin\Infra\Id\SnowflakeGenerator;
use Sandadmin\Infra\Id\SnowflakeNodePlan;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Infra\Id\SnowflakeUnavailableException;
use Sandadmin\Infra\Id\WorkermanIdHooks;
use Sandadmin\Infra\Http\CurlOutboundClient;
use Webman\Bootstrap;

/**
 * 发号 worker 启动装配：fork 后为每个 worker 建专用登记连接与见证客户端，
 * 领取一个窗口许可并挂载唯一发号实例。领取失败、配置冲突或资源不可用
 * 都在启动预算内拒启；热路径不进入网络或数据库调用。
 */
final class IdGeneratorGuard implements Bootstrap
{
    /**
     * @param array<mixed>|null $idgenConfig 测试注入；空取 config('idgen')
     * @param array<mixed>|null $processConfig 测试注入；空取 config('process')
     * @param array<mixed>|null $pluginConfig 测试注入；空取 config('plugin')
     * @param IdWorkerHooks|null $hooks 测试注入生命周期钩子；生产用 Workerman/PHP 钩子
     * @param IdNodeCommand|null $command 测试注入已装配租约命令；生产由本类按配置装配
     */
    public static function start(
        mixed $worker,
        ?array $idgenConfig = null,
        ?array $processConfig = null,
        ?array $pluginConfig = null,
        ?IdWorkerHooks $hooks = null,
        ?IdNodeCommand $command = null,
    ): void {
        $hooks ??= new WorkermanIdHooks();
        $rawIdgen = $idgenConfig ?? self::idgenConfig();
        if (($rawIdgen['allocation_mode'] ?? '') === '') {
            // 未选择 fixed/lease 即发号能力未启用；Runtime::next 仍 fail-closed。
            return;
        }
        try {
            $plan = SnowflakeNodePlan::fromConfigs(
                $processConfig ?? self::processConfig(),
                $pluginConfig ?? self::pluginConfig(),
            );
            $config = SnowflakeConfig::fromArray($rawIdgen, $plan->workerTotal);
            [$processName, $workerId] = self::workerIdentity($worker);
            $nodeId = null;
            if ($config->allocationMode === 'fixed') {
                if ($config->nodeBase === null) {
                    throw new SnowflakeConfigException('fixed 模式缺少节点基值');
                }
                $nodeId = $plan->resolveNodeId($config->nodeBase, $processName, $workerId);
            } else {
                // lease 不进入固定槽位布局，但仍要求 worker 身份属于已登记发号进程。
                $plan->assertWorker($processName, $workerId);
            }
            $command ??= self::command($config);
            if (self::isProduction()) {
                if ($config->productionEvidence === null || $config->productionEvidence === '') {
                    throw new SnowflakeConfigException('生产发号缺少可信见证准入证据，fixed/lease 默认停发');
                }
                $command->assertProductionAdmission();
            }
            $window = $nodeId !== null ? $command->acquire($nodeId) : $command->acquireAvailable();
            if ($window === null) {
                throw new SnowflakeConfigException('登记号段内没有可领取节点，启动拒绝');
            }
            $pid = getmypid();
            if (!is_int($pid)) {
                throw new SnowflakeConfigException('无法确认当前 worker 进程号，启动拒绝');
            }
            $generator = new LeasedSnowflake(
                new SnowflakeGenerator($window->nodeId),
                $window,
                $command,
                $config->maxBackwardsMs,
                $pid,
            );
            SnowflakeRuntime::mount($generator);
        } catch (SnowflakeConfigException|SnowflakeUnavailableException $error) {
            $hooks->alarm('发号器启动拒绝：' . $error->getMessage());
            if (is_object($worker)) {
                ProductionDebugGuard::haltMaster($worker);
            }
            throw $error;
        } catch (\Throwable $error) {
            $hooks->alarm('发号器启动拒绝：登记或见证资源不可用');
            if (is_object($worker)) {
                ProductionDebugGuard::haltMaster($worker);
            }
            throw new SnowflakeConfigException('登记或见证资源不可用，发号器启动拒绝', 0, $error);
        }

        $hooks->addTimer(SnowflakeConfig::RENEW_INTERVAL_MS / 1000, static function () use ($generator, $hooks): void {
            try {
                $generator->renew();
            } catch (SnowflakeUnavailableException $error) {
                $hooks->alarm('发号器续租失败并已停发：' . $error->reason->value);
            }
        });
        $hooks->addShutdown(static function () use ($generator, $command): void {
            $window = $generator->window();
            $generator->stop();
            try {
                $command->release($window);
            } catch (\Throwable) {
                // 释放结果不明时保持停发，占用由数据库到期时间收回。
            }
        });
    }

    /** 装配 worker/受控 CLI 共用的一次性专用租约协调器；返回前不发起网络或数据库写。 */
    public static function command(SnowflakeConfig $config): IdNodeCommand
    {
        $store = IdNodeStoreFactory::create($config);
        $target = $store->targetIdentity();
        $host = parse_url($config->witnessUrl, PHP_URL_HOST);
        $allowPrivate = is_string($host) && $host !== '' ? [$host] : [];
        $witnessPort = parse_url($config->witnessUrl, PHP_URL_PORT);
        $client = CurlOutboundClient::fromConfig([
            'connect_timeout_ms' => 100,
            'read_timeout_ms' => 250,
            'total_timeout_ms' => 250,
            'max_attempts' => 1,
            'retry_statuses' => [],
            'allow_private_hosts' => $allowPrivate,
            'allowed_ports' => [is_int($witnessPort) ? $witnessPort : 443],
            // 发号见证是启动控制面，不能把可用性再托付给 Redis 熔断后端。
            'circuit' => ['enabled' => false],
            'tls_ca_file' => $config->witnessCa,
            'tls_cert_file' => $config->witnessCert,
            'tls_key_file' => $config->witnessKey,
        ]);
        $witness = new HttpIdWindowWitness($client, $config->witnessUrl, $config->domainKey, $target);

        return new IdNodeCommand($store, $witness, $config);
    }

    /**
     * 进程身份：webman 进程对象取公开属性 name/id；测试可传 ['name'=>..,'id'=>..]。
     *
     * @return array{0:string,1:int}
     */
    private static function workerIdentity(mixed $worker): array
    {
        $vars = is_object($worker) ? get_object_vars($worker) : (is_array($worker) ? $worker : []);
        $name = $vars['name'] ?? '';
        $id = $vars['id'] ?? -1;

        return [is_string($name) ? $name : '', is_int($id) ? $id : -1];
    }

    private static function isProduction(): bool
    {
        $env = getenv('APP_ENV');
        $value = $env === false ? ($_ENV['APP_ENV'] ?? '') : $env;

        return is_string($value) && in_array(strtolower(trim($value)), ['production', 'prod'], true);
    }

    /** @return array<mixed> */
    private static function idgenConfig(): array
    {
        $config = config('idgen', []);

        return is_array($config) ? $config : [];
    }

    /** @return array<mixed> */
    private static function processConfig(): array
    {
        $config = config('process', []);

        return is_array($config) ? $config : [];
    }

    /** @return array<mixed> */
    private static function pluginConfig(): array
    {
        $config = config('plugin', []);

        return is_array($config) ? $config : [];
    }
}
