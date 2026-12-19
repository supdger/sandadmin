<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Bootstrap;

use Sandadmin\Infra\Db\DatabaseFailure;
use Sandadmin\Infra\Id\HttpIdWindowWitness;
use Sandadmin\Infra\Id\IdWorkerHooks;
use Sandadmin\Infra\Id\IdNodeCommand;
use Sandadmin\Infra\Id\IdNodeStoreFactory;
use Sandadmin\Infra\Id\LeasedSnowflake;
use Sandadmin\Infra\Id\LeaseWindow;
use Sandadmin\Infra\Id\LegacyIdPolicy;
use Sandadmin\Infra\Id\SnowflakeConfig;
use Sandadmin\Infra\Id\SnowflakeConfigException;
use Sandadmin\Infra\Id\SnowflakeGenerator;
use Sandadmin\Infra\Id\SnowflakeNodePlan;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Infra\Id\SnowflakeUnavailableException;
use Sandadmin\Infra\Id\StandaloneNodeCommand;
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
    private const RETRY_SECONDS = 10.0;

    /**
     * @param array<mixed>|null $idgenConfig 测试注入；空取 config('plugin.sandadmin.idgen')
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
        bool $fromRetry = false,
    ): void {
        if ($worker === null) {
            // `php webman <command>` 走同一 bootstrap 但没有 worker 身份；CLI 不占发号槽位。
            return;
        }
        $hooks ??= new WorkermanIdHooks();
        $injectedCommand = $command;
        $rawIdgen = $idgenConfig ?? self::idgenConfig();
        $mode = is_string($rawIdgen['allocation_mode'] ?? null) ? trim($rawIdgen['allocation_mode']) : '';
        if ($mode === 'standalone') {
            self::startStandalone($worker, $rawIdgen, $processConfig, $pluginConfig, $hooks);

            return;
        }
        if ($mode === '') {
            // SAND-DEV-BEGIN
            if (!self::hasExplicitIdgenConfig($rawIdgen) && self::localDevFallbackAllowed()) {
                self::startLocalDev($worker, $processConfig, $pluginConfig, $hooks);

                return;
            }
            // SAND-DEV-END
            // 未选择 standalone/fixed/lease 且不属于单机开发构建时，发号能力未启用；Runtime::next 仍 fail-closed。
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
            self::mount($command, $window, $config->maxBackwardsMs, $hooks);
        } catch (SnowflakeConfigException|SnowflakeUnavailableException $error) {
            if (DatabaseFailure::isConnectionFailure($error)) {
                $hooks->alarm('发号器登记数据库暂不可达，进程继续启动并按未就绪处理');
                self::retryLater($worker, $rawIdgen, $processConfig, $pluginConfig, $hooks, $injectedCommand, $fromRetry);

                return;
            }
            self::rejectStartup($worker, $hooks, $error);
        } catch (\Throwable $error) {
            if (DatabaseFailure::isConnectionFailure($error)) {
                $hooks->alarm('发号器登记数据库暂不可达，进程继续启动并按未就绪处理');
                self::retryLater($worker, $rawIdgen, $processConfig, $pluginConfig, $hooks, $injectedCommand, $fromRetry);

                return;
            }
            self::rejectStartup($worker, $hooks, new SnowflakeConfigException('登记或见证资源不可用，发号器启动拒绝', 0, $error), '登记或见证资源不可用');
        }
    }

    /**
     * 数据库恢复后由常驻定时器重新领取许可；成功挂载后回调只做空检查。
     *
     * @param array<mixed>|null $idgenConfig
     * @param array<mixed>|null $processConfig
     * @param array<mixed>|null $pluginConfig
     */
    private static function retryLater(
        mixed $worker,
        ?array $idgenConfig,
        ?array $processConfig,
        ?array $pluginConfig,
        IdWorkerHooks $hooks,
        ?IdNodeCommand $command,
        bool $fromRetry,
    ): void {
        if ($fromRetry) {
            return;
        }
        $hooks->addTimer(self::RETRY_SECONDS, static function () use ($worker, $idgenConfig, $processConfig, $pluginConfig, $hooks, $command): void {
            if (!SnowflakeRuntime::hasGenerator()) {
                self::start($worker, $idgenConfig, $processConfig, $pluginConfig, $hooks, $command, true);
            }
            if (SnowflakeRuntime::hasGenerator() && !LegacyIdPolicy::isReady()) {
                LegacyIdGuard::start($worker, null, $hooks, true);
            }
        });
    }

    private static function mount(IdNodeCommand $command, LeaseWindow $window, int $maxBackwardsMs, IdWorkerHooks $hooks): void
    {
        $pid = getmypid();
        if (!is_int($pid)) {
            throw new SnowflakeConfigException('无法确认当前 worker 进程号，启动拒绝');
        }
        $generator = new LeasedSnowflake(
            new SnowflakeGenerator($window->nodeId),
            $window,
            $command,
            $maxBackwardsMs,
            $pid,
        );
        SnowflakeRuntime::mount($generator);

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

    private static function rejectStartup(
        mixed $worker,
        IdWorkerHooks $hooks,
        SnowflakeConfigException|SnowflakeUnavailableException $error,
        ?string $alarmMessage = null,
    ): never {
        $hooks->alarm('发号器启动拒绝：' . ($alarmMessage ?? $error->getMessage()));
        if (is_object($worker)) {
            ProductionDebugGuard::haltMaster($worker);
        }

        throw $error;
    }

    /**
     * 任一集群发号键显式配置都不算单机空白配置；残缺或混配配置不得被单机模式吞掉。
     *
     * @param array<mixed> $config
     */
    private static function hasExplicitClusterIdgenConfig(array $config): bool
    {
        foreach ([
            'domain_key',
            'deployment_key',
            'node_range',
            'node_id',
            'registry_url',
            'witness_url',
            'witness_ca',
            'witness_cert',
            'witness_key',
            'production_evidence',
        ] as $key) {
            $value = $config[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return true;
            }
            if (!is_string($value) && $value !== null) {
                return true;
            }
        }

        return false;
    }

    private static function isSingleInstance(): bool
    {
        $env = getenv('SANDADMIN_INSTANCES');
        $value = $env === false ? ($_ENV['SANDADMIN_INSTANCES'] ?? null) : $env;
        if (!is_string($value) && !is_int($value)) {
            return false;
        }

        return trim((string) $value) === '1';
    }

    /**
     * 正式发布包单机最小发号装配：显式 allocation_mode=standalone，严格限制非生产且单实例。
     *
     * @param array<mixed> $rawIdgen
     * @param array<mixed>|null $processConfig
     * @param array<mixed>|null $pluginConfig
     */
    private static function startStandalone(
        mixed $worker,
        array $rawIdgen,
        ?array $processConfig,
        ?array $pluginConfig,
        IdWorkerHooks $hooks,
    ): void {
        try {
            if (self::isProduction()) {
                throw new SnowflakeConfigException('生产环境禁止使用 standalone 单机发号模式，请配置 fixed/lease 与独立见证');
            }
            if (!self::isSingleInstance()) {
                throw new SnowflakeConfigException('standalone 单机发号模式要求 SANDADMIN_INSTANCES=1，多实例或未声明单实例禁止启动');
            }
            if (self::hasExplicitClusterIdgenConfig($rawIdgen)) {
                throw new SnowflakeConfigException('standalone 单机发号模式禁止混配集群发号参数');
            }
            $maxBackwardsMs = self::standaloneBackwardsMs($rawIdgen['max_clock_backwards_ms'] ?? null);
            $plan = SnowflakeNodePlan::fromConfigs(
                $processConfig ?? self::processConfig(),
                $pluginConfig ?? self::pluginConfig(),
            );
            if ($plan->workerTotal > SnowflakeGenerator::NODE_MAX + 1) {
                throw new SnowflakeConfigException('单机发号进程总数超出雪花节点号上限，启动拒绝');
            }
            [$processName, $workerId] = self::workerIdentity($worker);
            $nodeId = $plan->resolveNodeId(0, $processName, $workerId);
            $command = new StandaloneNodeCommand();
            self::mountStandalone($command, $command->acquire($nodeId), $maxBackwardsMs);
        } catch (SnowflakeConfigException|SnowflakeUnavailableException $error) {
            self::rejectStartup($worker, $hooks, $error);
        } catch (\Throwable $error) {
            self::rejectStartup($worker, $hooks, new SnowflakeConfigException('单机发号器初始化失败，启动拒绝', 0, $error), '单机发号器初始化失败');
        }
    }

    private static function standaloneBackwardsMs(mixed $value): int
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return 10;
        }
        if (is_int($value)) {
            $ms = $value;
        } elseif (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            $ms = (int) trim($value);
        } else {
            throw new SnowflakeConfigException('idgen.max_clock_backwards_ms 必须是 1..100 的整数毫秒，推荐值 10');
        }
        if ($ms < 1 || $ms > SnowflakeConfig::NEXT_WAIT_MS) {
            throw new SnowflakeConfigException('idgen.max_clock_backwards_ms 必须是 1..100 的整数毫秒，推荐值 10');
        }

        return $ms;
    }

    private static function mountStandalone(StandaloneNodeCommand $command, LeaseWindow $window, int $maxBackwardsMs): void
    {
        $pid = getmypid();
        if (!is_int($pid)) {
            throw new SnowflakeConfigException('无法确认当前 worker 进程号，启动拒绝');
        }
        $wallClock = static fn (): int => (int) floor(microtime(true) * 1000);
        SnowflakeRuntime::mount(new LeasedSnowflake(
            new SnowflakeGenerator($window->nodeId),
            $window,
            $command,
            $maxBackwardsMs,
            $pid,
            $wallClock,
            $wallClock,
        ));
    }

    // SAND-DEV-BEGIN
    /**
     * 任一发号键显式配置都不算空白默认；残缺配置不得被本地兜底吞掉。
     *
     * @param array<mixed> $config
     */
    private static function hasExplicitIdgenConfig(array $config): bool
    {
        if (self::hasExplicitClusterIdgenConfig($config)) {
            return true;
        }
        $backwards = $config['max_clock_backwards_ms'] ?? null;

        return (is_string($backwards) && trim($backwards) !== '') || (!is_string($backwards) && $backwards !== null);
    }

    /** 空白发号配置只允许源码开发构建的单实例本地兜底；生产与多实例仍 fail-closed。 */
    private static function localDevFallbackAllowed(): bool
    {
        if (!class_exists(\Sandadmin\Infra\DevBuild::class) || !\Sandadmin\Infra\DevBuild::enabled() || self::isProduction()) {
            return false;
        }
        $env = getenv('SANDADMIN_INSTANCES');
        $value = $env === false ? ($_ENV['SANDADMIN_INSTANCES'] ?? null) : $env;
        if ($value === null) {
            return true;
        }
        if (!is_string($value) && !is_int($value)) {
            return false;
        }
        $instances = trim((string) $value);
        if ($instances === '') {
            return true;
        }

        return $instances === '1';
    }

    /**
     * @param array<mixed>|null $processConfig
     * @param array<mixed>|null $pluginConfig
     */
    private static function startLocalDev(
        mixed $worker,
        ?array $processConfig,
        ?array $pluginConfig,
        IdWorkerHooks $hooks,
    ): void {
        try {
            $plan = SnowflakeNodePlan::fromConfigs(
                $processConfig ?? self::processConfig(),
                $pluginConfig ?? self::pluginConfig(),
            );
            [$processName, $workerId] = self::workerIdentity($worker);
            $nodeId = $plan->resolveNodeId(0, $processName, $workerId);
            $command = new \Sandadmin\Infra\Id\DevNodeCommand();
            self::mountDev($command, $command->acquire($nodeId));
        } catch (SnowflakeConfigException|SnowflakeUnavailableException $error) {
            self::rejectStartup($worker, $hooks, $error);
        } catch (\Throwable $error) {
            self::rejectStartup($worker, $hooks, new SnowflakeConfigException('单机开发发号器初始化失败，启动拒绝', 0, $error), '单机开发发号器初始化失败');
        }
    }

    /** 单机开发许可没有外部租约可续或可释放；进程退出时许可随内存消失。 */
    private static function mountDev(\Sandadmin\Infra\Id\DevNodeCommand $command, LeaseWindow $window): void
    {
        $pid = getmypid();
        if (!is_int($pid)) {
            throw new SnowflakeConfigException('无法确认当前 worker 进程号，启动拒绝');
        }
        // 单机开发许可没有外部租约截止；这里单调钟与墙钟同轨，只为保留统一
        // LeasedSnowflake 外壳。Linux 挂起后真单调钟不计休眠，会把本机开发 worker 误熔断。
        $wallClock = static fn (): int => (int) floor(microtime(true) * 1000);
        SnowflakeRuntime::mount(new LeasedSnowflake(
            new SnowflakeGenerator($window->nodeId),
            $window,
            $command,
            10,
            $pid,
            $wallClock,
            $wallClock,
        ));
    }
    // SAND-DEV-END

    /** 装配 worker/受控 CLI 共用的一次性专用租约协调器；返回前不发起网络或数据库写。 */
    public static function command(SnowflakeConfig $config): IdNodeCommand
    {
        $store = IdNodeStoreFactory::create($config);
        $target = $store->targetIdentity();
        $host = parse_url($config->witnessUrl, PHP_URL_HOST);
        $allowPrivate = is_string($host) && $host !== '' ? [$host] : [];
        $client = CurlOutboundClient::fromConfig([
            'connect_timeout_ms' => 100,
            'read_timeout_ms' => 250,
            'total_timeout_ms' => 250,
            'max_attempts' => 1,
            'retry_statuses' => [],
            'allow_private_hosts' => $allowPrivate,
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
        $config = config('plugin.sandadmin.idgen', []);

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
