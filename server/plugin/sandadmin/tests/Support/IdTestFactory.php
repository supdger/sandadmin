<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Infra\Id\IdNodeTarget;
use Sandadmin\Infra\Id\LeaseWindow;
use Sandadmin\Infra\Id\SnowflakeConfig;

/** 租约测试公共构造：全部值显式给出，避免测试之间靠环境或静态状态传染。 */
final class IdTestFactory
{
    /** @param array<string,mixed> $override
     * @return array<string,mixed>
     */
    public static function configArray(array $override = []): array
    {
        return array_merge([
            'allocation_mode' => 'fixed',
            'domain_key' => 'test-domain',
            'deployment_key' => 'test-deployment',
            'node_range' => '100-109',
            'node_id' => '100',
            'max_clock_backwards_ms' => '10',
            'registry_url' => 'pgsql://registry.invalid/sand_test?sslmode=verify-full&connect_timeout=2',
            'witness_url' => 'https://witness.invalid',
            'witness_ca' => '/tmp/test-ca.pem',
            'witness_cert' => '/tmp/test-cert.pem',
            'witness_key' => '/tmp/test-key.pem',
        ], $override);
    }

    /** @param array<string,mixed> $override */
    public static function config(array $override = [], int $workerTotal = 1): SnowflakeConfig
    {
        return SnowflakeConfig::fromArray(self::configArray($override), $workerTotal);
    }

    public static function target(): IdNodeTarget
    {
        return new IdNodeTarget('postgres', 'cluster-test', 'sand_test', 'public', '127.0.0.1', 5432);
    }

    /** 与 test-domain/test-deployment/100-109 和 fake 物理目标绑定的登记/准入证据。 */
    public static function registrationEvidence(): string
    {
        return implode(';', [
            'target=' . self::target()->digest(),
            'domain=test-domain',
            'deployment=test-deployment',
            'range=100-109',
            'independent_witness=witness-review-001',
            'old_primary_isolation=isolation-review-001',
            'clean_range=clean-range-review-001',
            'approval=approval-review-001',
        ]);
    }

    public static function freezeEvidence(): string
    {
        return implode(';', [
            'target=' . self::target()->digest(),
            'domain=test-domain',
            'independent_witness=witness-freeze-review-001',
            'freeze=freeze-review-001',
            'approval=approval-freeze-review-001',
        ]);
    }

    public static function recoveryEvidence(): string
    {
        return implode(';', [
            'target=' . self::target()->digest(),
            'domain=test-domain',
            'old_primary_isolation=isolation-review-001',
            'recovery=recovery-review-001',
            'approval=approval-review-001',
        ]);
    }

    public static function window(int $nodeId = 100, int $startMs = 0, int $endMs = 0): LeaseWindow
    {
        if ($startMs === 0) {
            $startMs = (int) floor(microtime(true) * 1000) - 1000;
        }
        if ($endMs === 0) {
            $endMs = $startMs + 10000;
        }
        $monoAnchor = intdiv(hrtime(true), 1_000_000);
        $wallAnchor = (int) floor(microtime(true) * 1000);
        return new LeaseWindow(
            $nodeId,
            str_repeat('a', 32),
            random_bytes(32),
            1,
            $startMs,
            $endMs,
            $startMs + 15000,
            PHP_INT_MAX,
            'test-session',
            self::target(),
            $wallAnchor,
            $monoAnchor,
        );
    }
}
