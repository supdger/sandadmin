<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\MalformedDsnException;
use Doctrine\DBAL\Tools\DsnParser;

/**
 * @phpstan-import-type Params from DriverManager
 */
final class DatabaseUrlParser
{
    private const SCHEME_MAP = [
        'mysql' => 'pdo_mysql',
        'mysqli' => 'pdo_mysql',
        'pdo_mysql' => 'pdo_mysql',
        'pgsql' => 'pdo_pgsql',
        'postgres' => 'pdo_pgsql',
        'postgresql' => 'pdo_pgsql',
        'pdo_pgsql' => 'pdo_pgsql',
    ];

    /**
     * @phpstan-return Params
     */
    public static function parse(string $databaseUrl): array
    {
        $canonicalUrl = self::canonicalizeScheme($databaseUrl);
        try {
            $params = (new DsnParser(self::SCHEME_MAP))->parse(self::preserveQueryEncoding($canonicalUrl));
        } catch (MalformedDsnException $exception) {
            throw new \InvalidArgumentException('数据库连接 URL 格式非法', 0, $exception);
        }
        $driver = $params['driver'] ?? null;
        if (!is_string($driver) || !in_array($driver, ['pdo_mysql', 'pdo_pgsql'], true)) {
            throw new \InvalidArgumentException('数据库连接 URL 缺少受支持的 scheme');
        }

        return $params;
    }

    /**
     * @return 'pdo_mysql'|'pdo_pgsql'
     */
    public static function normalizeDriver(string $driver): string
    {
        $normalized = str_replace('-', '_', strtolower(trim($driver)));
        if (isset(self::SCHEME_MAP[$normalized])) {
            return self::SCHEME_MAP[$normalized];
        }

        throw new \InvalidArgumentException('不支持的数据库类型');
    }

    /**
     * Doctrine DsnParser 会先 rawurldecode 整个 query，再用 parse_str 二次解码；
     * 先把 query 里的 % 编成 %25，保证 %2B/%20 等标准 URL 编码只解码一次。
     */
    private static function preserveQueryEncoding(string $databaseUrl): string
    {
        $queryStart = strpos($databaseUrl, '?');
        if ($queryStart === false) {
            return $databaseUrl;
        }
        $prefix = substr($databaseUrl, 0, $queryStart + 1);
        $suffix = substr($databaseUrl, $queryStart + 1);
        $fragmentStart = strpos($suffix, '#');
        $query = $fragmentStart === false ? $suffix : substr($suffix, 0, $fragmentStart);
        $fragment = $fragmentStart === false ? '' : substr($suffix, $fragmentStart);

        return $prefix . str_replace('%', '%25', $query) . $fragment;
    }

    private static function canonicalizeScheme(string $databaseUrl): string
    {
        if (preg_match('/^([A-Za-z][A-Za-z0-9+.-]*):\/\//', $databaseUrl, $matches) !== 1) {
            throw new \InvalidArgumentException('数据库连接 URL 缺少 scheme');
        }
        $scheme = strtolower($matches[1]);
        self::normalizeDriver($scheme);

        return $scheme . substr($databaseUrl, strlen($matches[1]));
    }
}
