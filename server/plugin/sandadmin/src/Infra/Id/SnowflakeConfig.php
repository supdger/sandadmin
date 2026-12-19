<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

use Sandadmin\Infra\Db\DatabaseUrlParser;

/**
 * 发号器启动配置。所有值启动时冻结；fixed 与 lease 互斥，
 * 动态模式的固定基值必须保持未设置。配置对象只保存路径与连接串引用，
 * 不读取证书或数据库口令内容。
 */
final class SnowflakeConfig
{
    public const LEASE_TTL_MS = 15_000;
    public const WINDOW_AHEAD_MS = 10_000;
    public const RENEW_INTERVAL_MS = 3_000;
    public const CLOCK_SAMPLE_RTT_MS = 100;
    public const LOCAL_DEADLINE_MARGIN_MS = 250;
    public const SEAL_BUDGET_MS = 2_000;
    public const START_BUDGET_MS = 12_000;
    public const NEXT_WAIT_MS = 100;

    private function __construct(
        public readonly string $allocationMode,
        public readonly string $domainKey,
        public readonly string $deploymentKey,
        public readonly int $rangeStart,
        public readonly int $rangeEnd,
        public readonly ?int $nodeBase,
        public readonly int $maxBackwardsMs,
        public readonly string $registryUrl,
        public readonly string $witnessUrl,
        public readonly string $witnessCa,
        public readonly string $witnessCert,
        public readonly string $witnessKey,
        public readonly ?string $productionEvidence,
    ) {
    }

    /**
     * @param array<mixed> $config config('plugin.sandadmin.idgen') 原文
     * @param int|null $workerTotal fixed 模式本机发号进程总数；提供时校验全部槽位落在号段内
     *
     * @throws SnowflakeConfigException 任一必填项缺失、互斥冲突或非法
     */
    public static function fromArray(array $config, ?int $workerTotal = null): self
    {
        $mode = self::modeValue($config['allocation_mode'] ?? null);
        $domainKey = self::keyValue($config['domain_key'] ?? null, 'domain_key');
        $deploymentKey = self::keyValue($config['deployment_key'] ?? null, 'deployment_key');
        [$rangeStart, $rangeEnd] = self::parseRange($config['node_range'] ?? null);
        $maxBackwardsMs = self::intValue($config['max_clock_backwards_ms'] ?? null, 'max_clock_backwards_ms');
        if ($maxBackwardsMs < 1 || $maxBackwardsMs > self::NEXT_WAIT_MS) {
            throw new SnowflakeConfigException('idgen.max_clock_backwards_ms 必须是 1..100 的整数毫秒，推荐值 10');
        }

        $nodeValue = $config['node_id'] ?? null;
        $nodeBase = null;
        if ($mode === 'fixed') {
            $nodeBase = self::intValue($nodeValue, 'node_id');
            if ($nodeBase < $rangeStart || $nodeBase > $rangeEnd) {
                throw new SnowflakeConfigException(sprintf('节点基值 %d 不在本部署号段 %d-%d 内，疑似拿错配置', $nodeBase, $rangeStart, $rangeEnd));
            }
            if ($workerTotal !== null && $nodeBase + $workerTotal - 1 > $rangeEnd) {
                throw new SnowflakeConfigException(sprintf('节点基值 %d 加 %d 个发号进程需占用到 %d，超出号段上限 %d，扩号段或减少进程数', $nodeBase, $workerTotal, $nodeBase + $workerTotal - 1, $rangeEnd));
            }
        } elseif ($nodeValue !== null && $nodeValue !== '') {
            throw new SnowflakeConfigException('idgen.node_id 只允许 fixed 模式填写；lease 模式必须留空，包含 0 也拒绝');
        }

        $registryUrl = self::registryValue($config['registry_url'] ?? null);
        $witnessUrl = self::witnessUrlValue($config['witness_url'] ?? null);
        $witnessCa = self::pathValue($config['witness_ca'] ?? null, 'witness_ca');
        $witnessCert = self::pathValue($config['witness_cert'] ?? null, 'witness_cert');
        $witnessKey = self::pathValue($config['witness_key'] ?? null, 'witness_key');
        $productionEvidence = self::optionalEvidenceValue($config['production_evidence'] ?? null);

        return new self(
            $mode,
            $domainKey,
            $deploymentKey,
            $rangeStart,
            $rangeEnd,
            $nodeBase,
            $maxBackwardsMs,
            $registryUrl,
            $witnessUrl,
            $witnessCa,
            $witnessCert,
            $witnessKey,
            $productionEvidence,
        );
    }

    /** @return array{0:int,1:int} */
    private static function parseRange(mixed $value): array
    {
        if (is_string($value)) {
            if (preg_match('/^(\d+)-(\d+)$/', trim($value), $match) !== 1) {
                throw new SnowflakeConfigException('idgen.node_range 必填，格式 "起始-结束"，如 "0-1023"');
            }
            $value = [$match[1], $match[2]];
        }
        if (!is_array($value) || array_keys($value) !== [0, 1]) {
            throw new SnowflakeConfigException('idgen.node_range 必填，格式 [起始, 结束] 或 "起始-结束"，且只能有两个元素');
        }
        $start = self::intValue($value[0], 'node_range[0]');
        $end = self::intValue($value[1], 'node_range[1]');
        if ($start > $end) {
            throw new SnowflakeConfigException(sprintf('idgen.node_range 号段倒置：%d-%d', $start, $end));
        }
        if ($end > SnowflakeGenerator::NODE_MAX) {
            throw new SnowflakeConfigException(sprintf('idgen.node_range 结束号 %d 超出节点号上限 %d', $end, SnowflakeGenerator::NODE_MAX));
        }

        return [$start, $end];
    }

    private static function intValue(mixed $value, string $key): int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            return (int) $value;
        }
        throw new SnowflakeConfigException(sprintf('idgen.%s 必填且必须是 0 或正整数的严格字面量', $key));
    }

    private static function modeValue(mixed $value): string
    {
        if ($value === 'fixed' || $value === 'lease') {
            return $value;
        }
        throw new SnowflakeConfigException('idgen.allocation_mode 必填，且必须精确为 fixed 或 lease');
    }

    private static function keyValue(mixed $value, string $key): string
    {
        if (is_string($value) && preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $value) === 1) {
            return $value;
        }
        throw new SnowflakeConfigException(sprintf('idgen.%s 必填，格式为 [a-z0-9][a-z0-9-]{0,63}', $key));
    }

    private static function registryValue(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw new SnowflakeConfigException('idgen.registry_url 必填，必须指向已完成 0008 的权威写主');
        }
        $url = trim($value);
        try {
            $params = DatabaseUrlParser::parse($url);
        } catch (\InvalidArgumentException $error) {
            throw new SnowflakeConfigException('idgen.registry_url 必须是受支持的 pgsql/mysql DBAL DSN', 0, $error);
        }
        $driver = $params['driver'] ?? '';
        $parts = parse_url($url);
        $query = [];
        if (is_array($parts) && isset($parts['query'])) {
            parse_str($parts['query'], $query);
        }
        $connectTimeout = $query['connect_timeout'] ?? null;
        if (!is_string($connectTimeout) || preg_match('/^[1-3]$/', $connectTimeout) !== 1) {
            throw new SnowflakeConfigException('idgen.registry_url 必须显式 connect_timeout=1..3 秒');
        }
        if ($driver === 'pdo_pgsql') {
            if (($query['sslmode'] ?? null) !== 'verify-full') {
                throw new SnowflakeConfigException('idgen.registry_url 的 PostgreSQL 连接必须显式 sslmode=verify-full');
            }
        } elseif ($driver === 'pdo_mysql') {
            $ca = $query['ssl_ca'] ?? $query['sslca'] ?? $query['ssl_root_cert'] ?? null;
            $verify = $query['ssl_verify_server_cert'] ?? null;
            $verifyEnabled = $verify === '1' || $verify === 'true' || $verify === 'yes';
            if (!is_string($ca) || $ca === '' || !$verifyEnabled) {
                throw new SnowflakeConfigException('idgen.registry_url 的 MySQL 连接必须显式 ssl_ca 与 ssl_verify_server_cert=1');
            }
        }

        return $url;
    }

    private static function witnessUrlValue(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw new SnowflakeConfigException('idgen.witness_url 必填，且必须是独立见证端 HTTPS 根 URL');
        }
        $url = rtrim(trim($value), '/');
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || !isset($parts['host'])) {
            throw new SnowflakeConfigException('idgen.witness_url 必须是 HTTPS URL');
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new SnowflakeConfigException('idgen.witness_url 禁止携带凭据、query 或 fragment');
        }

        return $url;
    }

    private static function optionalEvidenceValue(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || strlen($value) > 1024 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new SnowflakeConfigException('idgen.production_evidence 格式非法');
        }

        return trim($value);
    }

    private static function pathValue(mixed $value, string $key): string
    {
        if (is_string($value) && str_starts_with($value, '/') && !str_contains($value, "\0")) {
            return $value;
        }
        throw new SnowflakeConfigException(sprintf('idgen.%s 必填，必须是部署注入文件的绝对路径', $key));
    }
}
