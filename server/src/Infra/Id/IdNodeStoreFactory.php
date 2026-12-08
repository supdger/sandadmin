<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Db\ProcessDatabase;

/**
 * 发号登记库安全装配工厂。只有这里能把生产 DSN 变成节点仓储：
 * 先验证显式 TLS 服务端证书材料与连接超时，再拿真实会话复核 TLS、写主
 * 和数据库侧执行/锁超时；任一条件不可证实都拒绝返回仓储。
 */
final class IdNodeStoreFactory
{
    private const STATEMENT_TIMEOUT_MS = 2_000;

    public static function create(SnowflakeConfig $config): IdNodeStore
    {
        self::assertTransportFiles($config->registryUrl);
        $database = new ProcessDatabase(['url' => $config->registryUrl]);
        $repository = new IdNodeRepository($database->dbal());
        if (!$repository->isWritePrimary()) {
            throw new IdNodeWriteException('登记库真实会话无法证实为权威写主', false);
        }
        if (!$repository->tlsVerified()) {
            throw new IdNodeWriteException('登记库真实会话未证实启用 TLS', false);
        }
        if (!$repository->enforceSessionTimeouts(self::STATEMENT_TIMEOUT_MS)) {
            throw new IdNodeWriteException('登记库真实会话无法证实执行与锁超时', false);
        }

        return $repository;
    }

    /** 证书文件必须是部署注入且可读的真实文件；DSN 语法形状仍由 SnowflakeConfig 先验。 */
    private static function assertTransportFiles(string $registryUrl): void
    {
        try {
            $params = DatabaseUrlParser::parse($registryUrl);
        } catch (\InvalidArgumentException $error) {
            throw new SnowflakeConfigException('登记库 DSN 无法解析', 0, $error);
        }
        $parts = parse_url($registryUrl);
        $query = [];
        if (is_array($parts) && isset($parts['query'])) {
            parse_str($parts['query'], $query);
        }
        $driver = $params['driver'] ?? '';
        if ($driver === 'pdo_pgsql') {
            self::assertReadableFile($query['sslrootcert'] ?? null, 'sslrootcert');
            return;
        }
        if ($driver === 'pdo_mysql') {
            self::assertReadableFile($query['ssl_ca'] ?? $query['sslca'] ?? $query['ssl_root_cert'] ?? null, 'ssl_ca');
            return;
        }
        throw new SnowflakeConfigException('登记库只支持 PostgreSQL 或 MySQL');
    }

    private static function assertReadableFile(mixed $value, string $key): void
    {
        if (!is_string($value) || !str_starts_with($value, '/') || str_contains($value, "\0") || !is_file($value) || !is_readable($value)) {
            throw new SnowflakeConfigException('登记库 TLS 参数 ' . $key . ' 必须指向可读绝对路径文件');
        }
    }
}
