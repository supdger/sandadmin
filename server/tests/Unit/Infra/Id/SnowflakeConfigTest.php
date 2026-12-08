<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Id;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Id\SnowflakeConfig;
use Sandadmin\Infra\Id\SnowflakeConfigException;
use Sandadmin\Tests\Support\IdTestFactory;

/** 节点租约配置：fixed/lease 互斥、必填项、号段、URL 与 TLS 校验。 */
final class SnowflakeConfigTest extends TestCase
{

    public function testModesAreMutuallyExclusive(): void
    {
        foreach ([['allocation_mode' => 'lease', 'node_id' => '0'], ['allocation_mode' => 'fixed', 'node_id' => '']] as $override) {
            $caught = false;
            try {
                IdTestFactory::config($override);
            } catch (SnowflakeConfigException) {
                $caught = true;
            }
            self::assertTrue($caught, 'fixed/lease 互斥配置必须拒绝');
        }
    }

    public function testFixedConfigAccepted(): void
    {
        $config = IdTestFactory::config();
        self::assertSame('fixed', $config->allocationMode);
        self::assertSame(100, $config->nodeBase);
        self::assertSame(100, $config->rangeStart);
        self::assertSame(109, $config->rangeEnd);
        self::assertSame(10, $config->maxBackwardsMs);
    }

    public function testLeaseRequiresEmptyNodeId(): void
    {
        $config = IdTestFactory::config(['allocation_mode' => 'lease', 'node_id' => '']);
        self::assertNull($config->nodeBase);
        $this->expectException(SnowflakeConfigException::class);
        IdTestFactory::config(['allocation_mode' => 'lease', 'node_id' => '0']);
    }

    public function testFixedRequiresNodeId(): void
    {
        $this->expectException(SnowflakeConfigException::class);
        IdTestFactory::config(['node_id' => '']);
    }

    public function testUnknownModeRejected(): void
    {
        $this->expectException(SnowflakeConfigException::class);
        IdTestFactory::config(['allocation_mode' => 'manual']);
    }

    public function testMissingThresholdRejected(): void
    {
        $this->expectException(SnowflakeConfigException::class);
        IdTestFactory::config(['max_clock_backwards_ms' => '']);
    }

    public function testThresholdAboveContractCapRejected(): void
    {
        $this->expectException(SnowflakeConfigException::class);
        IdTestFactory::config(['max_clock_backwards_ms' => '101']);
    }

    public function testInvertedRangeRejected(): void
    {
        $this->expectException(SnowflakeConfigException::class);
        IdTestFactory::config(['node_range' => '109-100']);
    }

    public function testRangeBeyondNodeMaxRejected(): void
    {
        $this->expectException(SnowflakeConfigException::class);
        IdTestFactory::config(['node_range' => '0-8192']);
    }

    public function testFixedNodeOutsideRangeRejected(): void
    {
        $this->expectException(SnowflakeConfigException::class);
        IdTestFactory::config(['node_id' => '200']);
    }

    public function testWorkerTotalBeyondRangeRejected(): void
    {
        $this->expectException(SnowflakeConfigException::class);
        IdTestFactory::config([], 11);
    }

    public function testInvalidDomainKeyRejected(): void
    {
        $this->expectException(SnowflakeConfigException::class);
        IdTestFactory::config(['domain_key' => 'Bad_Key']);
    }

    public function testRegistryMustVerifyTls(): void
    {
        $this->expectException(SnowflakeConfigException::class);
        IdTestFactory::config(['registry_url' => 'pgsql://registry.invalid/sand_test']);
    }


    public function testRegistryRequiresExplicitConnectTimeout(): void
    {
        $this->expectException(SnowflakeConfigException::class);
        $this->expectExceptionMessageMatches('/connect_timeout/');
        IdTestFactory::config(['registry_url' => 'pgsql://registry.invalid/sand_test?sslmode=verify-full']);
    }

    public function testWitnessUrlRejectsCredentialsAndQuery(): void
    {
        $this->expectException(SnowflakeConfigException::class);
        IdTestFactory::config(['witness_url' => 'https://u:p@witness.invalid/path?x=1']);
    }

    public function testWitnessFilesMustBeAbsolute(): void
    {
        $this->expectException(SnowflakeConfigException::class);
        IdTestFactory::config(['witness_ca' => 'ca.pem']);
    }

    public function testEnvZeroNodeBaseAccepted(): void
    {
        $keys = [
            'SAND_IDGEN_ALLOCATION_MODE' => 'fixed',
            'SAND_IDGEN_DOMAIN_KEY' => 'test-domain',
            'SAND_IDGEN_DEPLOYMENT_KEY' => 'test-deployment',
            'SAND_IDGEN_NODE_RANGE' => '0-1023',
            'SAND_IDGEN_NODE_ID' => '0',
            'SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS' => '10',
            'SAND_IDGEN_REGISTRY_URL' => 'pgsql://registry.invalid/sand_test?sslmode=verify-full&connect_timeout=2',
            'SAND_IDGEN_WITNESS_URL' => 'https://witness.invalid',
            'SAND_IDGEN_WITNESS_CA' => '/tmp/ca.pem',
            'SAND_IDGEN_WITNESS_CERT' => '/tmp/cert.pem',
            'SAND_IDGEN_WITNESS_KEY' => '/tmp/key.pem',
        ];
        foreach ($keys as $key => $value) {
            putenv($key . '=' . $value);
        }
        try {
            $configFile = require dirname(__DIR__, 4) . '/config/idgen.php';
            self::assertIsArray($configFile);
            $config = SnowflakeConfig::fromArray($configFile, 1);
            self::assertSame(0, $config->nodeBase);
        } finally {
            foreach (array_keys($keys) as $key) {
                putenv($key);
            }
        }
    }
}
