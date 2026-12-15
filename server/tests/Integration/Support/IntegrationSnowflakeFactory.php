<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Support;

use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Id\IdNodeCommand;
use Sandadmin\Infra\Id\IdNodeRepository;
use Sandadmin\Infra\Id\IdNodeTarget;
use Sandadmin\Infra\Id\LeasedSnowflake;
use Sandadmin\Infra\Id\SnowflakeConfig;
use Sandadmin\Infra\Id\SnowflakeGenerator;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Infra\Id\SnowflakeUnavailableException;
use Sandadmin\Infra\Id\SnowflakeUnavailableReason;
use Sandadmin\Tests\Support\FileWindowWitness;
use Sandadmin\Tests\Support\IdTestFactory;

/** 集成测试发号器：用真实主库条件写与文件持久化见证领取、续租和释放租约。 */
final class IntegrationSnowflakeFactory
{
    private const DOMAIN = 'integration-id-domain';
    private const DEPLOYMENT = 'integration-runtime';
    private const RANGE_START = 200;
    private const RANGE_END = 399;

    private static ?LeasedSnowflake $active = null;

    private static ?IdNodeCommand $activeCommand = null;

    private function __construct()
    {
    }

    public static function create(): LeasedSnowflake
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            throw new \RuntimeException('集成发号器需要 SAND_TEST_DB_URL');
        }
        $connection = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        $repository = new IdNodeRepository($connection);
        $target = $repository->targetIdentity();
        $witnessPath = sys_get_temp_dir() . '/sand-integration-witness-' . substr(hash('sha256', $target->digest()), 0, 24) . '.state';
        $witness = new FileWindowWitness($witnessPath, $target, self::DOMAIN);
        $config = IdTestFactory::config([
            'allocation_mode' => 'lease',
            'domain_key' => self::DOMAIN,
            'deployment_key' => self::DEPLOYMENT,
            'node_range' => self::RANGE_START . '-' . self::RANGE_END,
            'node_id' => '',
        ]);
        $command = new IdNodeCommand($repository, $witness, $config);
        if ($witness->readDomain()->deployment(self::DEPLOYMENT) === null) {
            $command->registerRange(self::registrationEvidence($target));
        }
        $window = null;
        for ($nodeId = self::RANGE_START; $nodeId <= self::RANGE_END; $nodeId++) {
            try {
                $candidate = $command->acquire($nodeId);
                $wallNowMs = (int) floor(microtime(true) * 1000);
                if ($candidate->startMs <= $wallNowMs + SnowflakeConfig::NEXT_WAIT_MS) {
                    $window = $candidate;
                    break;
                }
                // 复用节点时水位可能留到上一个十秒窗口尽头；测试不能把一个
                // 长时间不可发号的许可当可用结果，释放后改扫未用节点。
                try {
                    $command->release($candidate);
                } catch (\Throwable) {
                    // 未激活候选的释放失败不遮蔽后续节点扫描。
                }
            } catch (SnowflakeUnavailableException $error) {
                if (!in_array($error->reason, [SnowflakeUnavailableReason::NodeBusy, SnowflakeUnavailableReason::WindowExhausted], true)) {
                    throw $error;
                }
            }
        }
        if ($window === null) {
            throw new SnowflakeUnavailableException(
                SnowflakeUnavailableReason::NodeBusy,
                '集成发号号段没有可领取节点',
            );
        }

        $generator = new LeasedSnowflake(
            new SnowflakeGenerator($window->nodeId),
            $window,
            $command,
            10,
            getmypid() ?: 1,
        );
        self::$active = $generator;
        self::$activeCommand = $command;

        return $generator;
    }

    /** 当前租约仍可用就复用；只在缺失或已熔断时重新领取。 */
    public static function ensureRuntime(): LeasedSnowflake
    {
        if (SnowflakeRuntime::hasGenerator()) {
            try {
                $generator = SnowflakeRuntime::generator();
                $remainingMs = $generator->window()->deadlineMonoMs - intdiv(hrtime(true), 1_000_000);
                if (!$generator->stopped() && $remainingMs > 0) {
                    if (!$generator->isReady() || $remainingMs < 5_000) {
                        $generator->renew();
                    }
                    if ($generator->isReady()) {
                        return $generator;
                    }
                }
            } catch (SnowflakeUnavailableException) {
                // 落入下方重新领取。
            }
        }

        return self::remountRuntime();
    }


    /** 测试进程没有续租定时器；发号前调用，窗口或租约不足时当场续租。 */
    public static function renewRuntime(): LeasedSnowflake
    {
        $generator = self::ensureRuntime();
        $wallNowMs = (int) floor(microtime(true) * 1000);
        $windowRemainingMs = $generator->window()->endMs - $wallNowMs;
        $leaseRemainingMs = $generator->window()->deadlineMonoMs - intdiv(hrtime(true), 1_000_000);
        if ($generator->isReady() && $windowRemainingMs > 9_000 && $leaseRemainingMs > 5_000) {
            return $generator;
        }
        if ($generator->window()->startMs > $wallNowMs + SnowflakeConfig::NEXT_WAIT_MS) {
            return self::remountRuntime();
        }
        try {
            $generator->renew();
        } catch (SnowflakeUnavailableException) {
            return self::remountRuntime();
        }

        return $generator;
    }

    /** 当前许可不可用时先释放旧租约再重领，避免长套件中的空闲租约污染后续用例。 */
    public static function remountRuntime(): LeasedSnowflake
    {
        self::releaseActiveForOwner();
        SnowflakeRuntime::reset();
        $generator = self::create();
        SnowflakeRuntime::mount($generator);

        return $generator;
    }

    private static function releaseActiveForOwner(): void
    {
        $generator = self::$active;
        $command = self::$activeCommand;
        $pid = getmypid();
        if (!$generator instanceof LeasedSnowflake || !$command instanceof IdNodeCommand || !is_int($pid) || $generator->ownerPid !== $pid) {
            return;
        }
        $window = $generator->window();
        $generator->stop();
        try {
            $command->release($window);
        } catch (\Throwable) {
            // 租约到期后仍由主库收回；清理失败不能掩盖正在验收的业务断言。
        }
    }

    private static function registrationEvidence(IdNodeTarget $target): string
    {
        return implode(';', [
            'target=' . $target->digest(),
            'domain=' . self::DOMAIN,
            'deployment=' . self::DEPLOYMENT,
            'range=' . self::RANGE_START . '-' . self::RANGE_END,
            'independent_witness=integration-witness-200',
            'old_primary_isolation=integration-isolation-200',
            'clean_range=integration-clean-range-200',
            'approval=integration-approval-200',
        ]);
    }
}
