<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\sandadmin\app\command;

use PDO;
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

    /** @return array<string, string> */
    public static function parseEnvFile(string $file): array
    {
        return SetupEnvironment::parseEnvFile($file);
    }

    /**
     * @param array<string, string> $database
     * @return array<string, string>
     */
    public static function defaultEnv(array $database): array
    {
        return SetupEnvironment::defaultEnv($database);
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
        return SetupEnvironment::requiredEnvKeys();
    }

    /**
     * @param array<string, string> $values
     * @return list<string>
     */
    public static function envProblems(array $values): array
    {
        return SetupEnvironment::envProblems($values);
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
    public static function connectDatabase(array $values): PDO
    {
        return SetupEnvironment::connectDatabase($values);
    }

    /**
     * @param array<string, string> $values
     */
    public static function databaseUrl(array $values): string
    {
        return SetupEnvironment::databaseUrl($values);
    }

    public static function generatePassword(): string
    {
        return SetupEnvironment::generatePassword();
    }

    public static function portAvailable(int $port): ?bool
    {
        return SetupEnvironment::portAvailable($port);
    }
}
