<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\sandadmin\app\command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PDO;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Module\Auth\AdminInitializer;
use Sandadmin\Module\Setup\SetupEnvironment;

/**
 * 命令行安装入口的内核环境适配器。
 * 实现固定在内核，网页向导和命令行不会各自生成密钥或写配置。
 */
final class InstallEnvironment
{
    public const DEFAULT_PORT = SetupEnvironment::DEFAULT_PORT;

    public static function serverRoot(): string
    {
        return SetupEnvironment::serverRoot();
    }

    public static function envPath(): string
    {
        return SetupEnvironment::envPath();
    }

    public static function runtimePath(string $suffix = ''): string
    {
        return SetupEnvironment::runtimePath($suffix);
    }

    /** @return array<string, string> */
    public static function parseEnvFile(string $file): array
    {
        return SetupEnvironment::parseEnvFile($file);
    }

    /**
     * @param array<string, string> $database
     * @param array<string, string> $existing
     * @return array<string, string>
     */
    public static function defaultEnv(
        #[\SensitiveParameter] array $database,
        #[\SensitiveParameter] array $existing = [],
        ?string $siteOrigin = null,
    ): array {
        return SetupEnvironment::defaultEnv($database, $existing, $siteOrigin);
    }

    /**
     * 重配置时先读既有 .env 再增量合并，保留合法既有密钥与部署项。
     *
     * @param array<string, string> $database
     * @return array<string, string>
     */
    public static function reconfigureEnv(string $file, #[\SensitiveParameter] array $database): array
    {
        $state = is_file($file) ? SetupEnvironment::parseDotenvState($file) : ['values' => [], 'raw' => []];

        return SetupEnvironment::defaultEnv($database, $state['values'], null, true, $state['raw']);
    }

    /**
     * @param array<string, string> $values
     * @return array<string, string>
     */
    public static function fillMissingSecrets(array $values): array
    {
        return SetupEnvironment::fillMissingSecrets($values);
    }

    /** @param array<string, string> $values */
    public static function renderEnv(array $values): string
    {
        return SetupEnvironment::renderEnv($values);
    }

    /** @param array<string, string> $values */
    public static function writeEnvFile(array $values): void
    {
        SetupEnvironment::writeEnvFile($values);
    }

    /** @param array<string, string> $secrets */
    public static function writeSecretValues(string $file, array $secrets): void
    {
        SetupEnvironment::writeSecretValues($file, $secrets);
    }

    /** @return list<string> */
    public static function requiredEnvKeys(): array
    {
        return [...SetupEnvironment::requiredEnvKeys(), 'SAND_IDGEN_ALLOCATION_MODE'];
    }

    /**
     * @param array<string, string> $values
     * @return list<string>
     */
    public static function envProblems(array $values): array
    {
        $problems = SetupEnvironment::envProblems($values);
        if (!array_key_exists('SAND_IDGEN_ALLOCATION_MODE', $values) || trim($values['SAND_IDGEN_ALLOCATION_MODE']) === '') {
            $problems[] = '缺少 SAND_IDGEN_ALLOCATION_MODE';
        }

        return array_values(array_unique([...$problems, ...self::idgenProblems($values)]));
    }

    /**
     * 与 IdGeneratorGuard 启动守卫保持同口径的发号配置校验。
     *
     * @param array<string, string> $values
     * @return list<string>
     */
    private static function idgenProblems(array $values): array
    {
        $problems = [];
        $mode = trim($values['SAND_IDGEN_ALLOCATION_MODE'] ?? '');
        if ($mode === '') {
            return $problems;
        }
        if (!in_array($mode, ['standalone', 'fixed', 'lease'], true)) {
            $problems[] = 'SAND_IDGEN_ALLOCATION_MODE 只支持 standalone、fixed 或 lease';

            return $problems;
        }
        $appEnv = strtolower(trim($values['APP_ENV'] ?? ''));
        $isProduction = in_array($appEnv, ['production', 'prod'], true);
        if ($mode === 'standalone') {
            if ($isProduction) {
                $problems[] = '生产环境禁止使用 SAND_IDGEN_ALLOCATION_MODE=standalone，请改配 fixed 或 lease 并接入独立见证';
            }
            if (trim($values['SANDADMIN_INSTANCES'] ?? '') !== '1') {
                $problems[] = 'SAND_IDGEN_ALLOCATION_MODE=standalone 要求 SANDADMIN_INSTANCES=1';
            }
            foreach ([
                'SAND_IDGEN_DOMAIN_KEY',
                'SAND_IDGEN_DEPLOYMENT_KEY',
                'SAND_IDGEN_NODE_RANGE',
                'SAND_IDGEN_NODE_ID',
                'SAND_IDGEN_REGISTRY_URL',
                'SAND_IDGEN_WITNESS_URL',
                'SAND_IDGEN_WITNESS_CA',
                'SAND_IDGEN_WITNESS_CERT',
                'SAND_IDGEN_WITNESS_KEY',
                'SAND_IDGEN_PRODUCTION_EVIDENCE',
            ] as $clusterKey) {
                if (trim($values[$clusterKey] ?? '') !== '') {
                    $problems[] = "SAND_IDGEN_ALLOCATION_MODE=standalone 禁止混配 {$clusterKey}";
                }
            }

            return $problems;
        }

        foreach ([
            'SAND_IDGEN_DOMAIN_KEY',
            'SAND_IDGEN_DEPLOYMENT_KEY',
            'SAND_IDGEN_NODE_RANGE',
            'SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS',
            'SAND_IDGEN_REGISTRY_URL',
            'SAND_IDGEN_WITNESS_URL',
            'SAND_IDGEN_WITNESS_CA',
            'SAND_IDGEN_WITNESS_CERT',
            'SAND_IDGEN_WITNESS_KEY',
        ] as $required) {
            if (trim($values[$required] ?? '') === '') {
                $problems[] = "{$mode} 发号模式缺少 {$required}";
            }
        }
        if ($mode === 'fixed' && trim($values['SAND_IDGEN_NODE_ID'] ?? '') === '') {
            $problems[] = 'fixed 发号模式缺少 SAND_IDGEN_NODE_ID';
        }
        if ($mode === 'lease' && trim($values['SAND_IDGEN_NODE_ID'] ?? '') !== '') {
            $problems[] = 'lease 发号模式禁止填写 SAND_IDGEN_NODE_ID';
        }
        if ($isProduction && trim($values['SAND_IDGEN_PRODUCTION_EVIDENCE'] ?? '') === '') {
            $problems[] = '生产发号模式缺少 SAND_IDGEN_PRODUCTION_EVIDENCE';
        }

        return $problems;
    }

    /**
     * @param array<string, string> $values
     * @return array<string, string>
     */
    public static function databaseValues(array $values): array
    {
        return SetupEnvironment::databaseValues($values);
    }

    public static function normalizeDbType(string $type): string
    {
        return SetupEnvironment::normalizeDbType($type);
    }

    /** @param array<string, string> $values */
    public static function connectDatabase(#[\SensitiveParameter] array $values): PDO
    {
        return SetupEnvironment::connectDatabase($values);
    }

    /**
     * 创建 Doctrine DBAL 连接，供 sand:install 复用内核领域服务（如 AdminInitializer）。
     *
     * @param array<string, string> $values
     */
    public static function connectDbal(#[\SensitiveParameter] array $values): Connection
    {
        return DriverManager::getConnection(DatabaseUrlParser::parse(self::databaseUrl($values)));
    }

    /**
     * 迁移执行器用的无明文输出 DSN 字符串；调用方不得打印它。
     *
     * @param array<string, string> $values
     */
    public static function databaseUrl(array $values): string
    {
        return SetupEnvironment::databaseUrl($values);
    }

    public static function generatePassword(): string
    {
        return AdminInitializer::generatePassword();
    }

    public static function portAvailable(int $port): ?bool
    {
        return SetupEnvironment::portAvailable($port);
    }
}
