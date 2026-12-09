<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Setup;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Migration\ManualRecoveryPoint;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationCommand;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationRunner;

/**
 * 平滑升级 CLI：先验证工作区与版本，再做逻辑备份和回滚清单，
 * 最后执行增量迁移。任一步失败都会在 manifest 里留下明确恢复点。
 */
final class UpgradeCommand
{
    /** @param list<string> $argv */
    public static function main(array $argv, string $serverRoot): int
    {
        try {
            $options = CliOptions::parse(array_slice($argv, 1));
            if (CliOptions::hasFlag($options, 'help')) {
                self::printUsage();
                return 0;
            }
            $rollback = CliOptions::readText($options, 'rollback');
            if (is_string($rollback) && $rollback !== '') {
                return self::rollback($options, $serverRoot, $rollback);
            }

            return self::run($options, $serverRoot);
        } catch (SetupException $error) {
            fwrite(STDERR, '升级失败：' . $error->getMessage() . "\n");
            return 1;
        } catch (\Throwable $error) {
            fwrite(STDERR, '升级失败：' . $error->getMessage() . "\n");
            return 1;
        }
    }

    /** @param array<string, string|bool> $options */
    public static function run(array $options, string $serverRoot): int
    {
        self::assertWorkspace($serverRoot);
        $databaseUrl = SetupConnector::resolveDatabaseUrl($options);
        $connection = SetupConnector::connectDatabase($databaseUrl);
        try {
            $version = CliOptions::readText($options, 'version') ?? self::nextVersion($connection);
            self::assertVersion($version);
            $current = self::currentVersion($connection);
            if ($current !== null && version_compare($version, $current, '<')) {
                throw new SetupException('目标版本低于当前安装版本：' . $version . ' < ' . $current);
            }

            $runner = self::runner($connection, $serverRoot, $options, 'precheck');
            $status = $runner->status();
            $pending = [];
            foreach ($status['pending'] as $file) {
                $pending[] = ['namespace' => $file->namespace, 'version' => $file->version];
            }
            echo '当前版本：' . ($current ?? '未登记') . '；目标版本：' . $version . "\n";
            echo '待执行迁移：' . ($pending === [] ? '无' : (string) count($pending)) . "\n";
            if (CliOptions::hasFlag($options, 'check-only')) {
                echo "PASS 检查模式结束：未写备份、未执行迁移\n";
                return 0;
            }

            $backupDir = CliOptions::readText($options, 'backup-dir') ?? $serverRoot . '/runtime/upgrade';
            $stamp = gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(4));
            $backupFile = rtrim($backupDir, '/') . '/backup-' . $version . '-' . $stamp . '.jsonl.gz';
            $manifestFile = rtrim($backupDir, '/') . '/rollback-' . $version . '-' . $stamp . '.json';
            $preVersions = self::appliedVersions($connection);
            $snapshot = LogicalBackup::snapshot($connection, $backupFile);
            $verified = LogicalBackup::verify($backupFile);
            if ($verified['sha256'] !== $snapshot['sha256']) {
                throw new SetupException('备份写后校验失败');
            }

            $manifest = [
                'format' => 1,
                'state' => 'backup_ready',
                'created_time' => gmdate('Y-m-d\TH:i:s\Z'),
                'from_version' => $current,
                'target_version' => $version,
                'database' => self::databaseIdentity($connection),
                'backup' => [
                    'file' => $backupFile,
                    'sha256' => $snapshot['sha256'],
                    'tables' => $snapshot['tables'],
                    'rows' => $snapshot['rows'],
                ],
                'pre_versions' => $preVersions,
                'pending' => $pending,
                'executed' => [],
                'migrations_dir' => self::migrationsDir($connection, $serverRoot, $options),
                'error' => null,
            ];
            self::writeManifest($manifestFile, $manifest);
            echo 'PASS 逻辑备份完成：' . $backupFile . '（' . $snapshot['rows'] . " 行，sha256 已校验）\n";
            echo 'PASS 回滚清单已写入：' . $manifestFile . "\n";

            try {
                $runner = self::runner($connection, $serverRoot, $options, 'backup:' . $manifestFile);
                $report = $runner->upgrade();
                OrmHelperBootstrap::ensure($connection, $serverRoot);
                $executed = $report['executed'];
                $manifest['executed'] = $executed;
                $manifest['state'] = 'upgraded';
                self::assertRuntime($serverRoot);
                $after = self::runner($connection, $serverRoot, $options, 'postcheck')->status();
                if ($after['pending'] !== []) {
                    throw new SetupException('迁移执行后仍有待执行项，配置校验未通过');
                }
                self::finishInstallVersion($connection, $version);
                self::writeManifest($manifestFile, $manifest);
            } catch (\Throwable $error) {
                $manifest['state'] = 'failed';
                $manifest['error'] = $error->getMessage();
                self::writeManifest($manifestFile, $manifest);
                throw new SetupException(
                    '迁移或配置校验失败，恢复点已记录：' . $manifestFile . '；确认后执行 php server/bin/upgrade.php --rollback='
                    . $manifestFile . ' --dsn=<同一数据库>',
                    0,
                    $error,
                );
            }

            foreach ($executed as $item) {
                echo 'PASS 迁移 ' . $item['version'] . ' 完成（' . $item['execution_ms'] . "ms）\n";
            }
            echo "PASS 缓存与配置检查完成\n";
            echo "OK 升级完成；回滚清单：" . $manifestFile . "\n";

            return 0;
        } finally {
            $connection->close();
        }
    }

    /** @param array<string, string|bool> $options */
    private static function rollback(array $options, string $serverRoot, string $manifestFile): int
    {
        self::assertWorkspace($serverRoot);
        $manifest = self::readManifest($manifestFile);
        $backup = $manifest['backup'];
        if (!is_array($backup)) {
            throw new SetupException('回滚清单缺少 backup');
        }
        $backupFile = self::manifestString($backup, 'file');
        $expectedHash = self::manifestString($backup, 'sha256');
        $verified = LogicalBackup::verify($backupFile);
        if ($verified['sha256'] !== $expectedHash) {
            throw new SetupException('备份 sha256 与回滚清单不符，拒绝回滚');
        }

        $databaseUrl = SetupConnector::resolveDatabaseUrl($options);
        $connection = SetupConnector::connectDatabase($databaseUrl);
        try {
            $identity = self::databaseIdentity($connection);
            $recorded = $manifest['database'];
            if (!is_array($recorded) || ($recorded['driver'] ?? null) !== $identity['driver'] || ($recorded['database'] ?? null) !== $identity['database']) {
                throw new SetupException('回滚清单不属于当前数据库，拒绝回滚');
            }
            if ($verified['driver'] !== $identity['driver'] || $verified['database'] !== $identity['database']) {
                throw new SetupException('备份文件不属于当前数据库，拒绝回滚');
            }
            $executed = $manifest['executed'];
            if (!is_array($executed)) {
                throw new SetupException('回滚清单 executed 格式非法');
            }

            echo '回滚方式：恢复升级前逻辑备份，不执行生产 down 迁移；本次升级迁移 ' . count($executed) . " 项\n";
            LogicalBackup::restore($connection, $backupFile);
            echo 'PASS 数据库已恢复到备份时点（' . $verified['rows'] . " 行）\n";
            echo "OK 回滚完成\n";

            return 0;
        } finally {
            $connection->close();
        }
    }

    private static function assertWorkspace(string $serverRoot): void
    {
        $required = [
            $serverRoot . '/vendor/autoload.php' => 'Composer 依赖',
            $serverRoot . '/database/migrations' => '迁移目录',
            $serverRoot . '/config' => '配置目录',
        ];
        $missing = [];
        foreach ($required as $path => $label) {
            if (!file_exists($path)) {
                $missing[] = $label . '(' . $path . ')';
            }
        }
        if ($missing !== []) {
            throw new SetupException('工作区不完整：' . implode('、', $missing));
        }
        if (!is_writable($serverRoot . '/runtime') && !is_writable($serverRoot)) {
            throw new SetupException('工作区运行目录不可写');
        }
    }

    private static function assertRuntime(string $serverRoot): void
    {
        foreach (['database.php', 'redis.php', 'cache.php', 'session.php'] as $file) {
            if (!is_file($serverRoot . '/config/' . $file)) {
                throw new SetupException('配置文件缺失：' . $file);
            }
        }
        $runtime = $serverRoot . '/runtime';
        if (!is_dir($runtime) && !mkdir($runtime, 0700, true) && !is_dir($runtime)) {
            throw new SetupException('运行缓存目录创建失败：' . $runtime);
        }
        if (!is_writable($runtime)) {
            throw new SetupException('运行缓存目录不可写：' . $runtime);
        }
    }

    private static function assertVersion(string $version): void
    {
        if (preg_match('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.\-]+)?$/', $version) !== 1) {
            throw new SetupException('版本号必须是 x.y.z 形式：' . $version);
        }
    }

    /** @param array<string, string|bool> $options */
    private static function runner(Connection $connection, string $serverRoot, array $options, string $point): MigrationRunner
    {
        $catalog = MigrationCatalog::load(['host' => self::migrationsDir($connection, $serverRoot, $options)]);

        return new MigrationRunner($connection, $catalog, new ManualRecoveryPoint($point), 'upgrade-cli');
    }

    /** @param array<string, string|bool> $options */
    private static function migrationsDir(Connection $connection, string $serverRoot, array $options): string
    {
        $baseDir = CliOptions::readText($options, 'migrations') ?? $serverRoot . '/database/migrations';

        return MigrationCommand::resolveMigrationsDir($baseDir, MigrationDialect::fromConnection($connection));
    }

    private static function currentVersion(Connection $connection): ?string
    {
        if (!self::hasTable($connection, 'sand_system_installation')) {
            throw new SetupException('当前库没有安装记录，请先执行 install.php');
        }
        $value = $connection->fetchOne('SELECT host_version FROM sand_system_installation WHERE id = 1');

        return is_string($value) ? $value : null;
    }

    private static function nextVersion(Connection $connection): string
    {
        $current = self::currentVersion($connection) ?? '1.0.0';
        $parts = explode('.', $current);
        $patch = isset($parts[2]) ? (int) $parts[2] + 1 : 1;

        return (int) $parts[0] . '.' . (int) ($parts[1] ?? 0) . '.' . $patch;
    }

    private static function finishInstallVersion(Connection $connection, string $version): void
    {
        $connection->executeStatement(
            'UPDATE sand_system_installation SET host_version = :version, update_time = CURRENT_TIMESTAMP WHERE id = 1',
            ['version' => $version],
        );
    }

    /** @return array<string, string> */
    private static function appliedVersions(Connection $connection): array
    {
        if (!self::hasTable($connection, 'sand_system_schema_migration')) {
            return [];
        }
        $rows = $connection->fetchAllAssociative(
            "SELECT namespace, MAX(version) AS newest FROM sand_system_schema_migration"
            . " WHERE status = 'applied' GROUP BY namespace ORDER BY namespace",
        );
        $versions = [];
        foreach ($rows as $row) {
            if (is_string($row['namespace'] ?? null) && is_string($row['newest'] ?? null)) {
                $versions[$row['namespace']] = $row['newest'];
            }
        }

        return $versions;
    }

    private static function hasTable(Connection $connection, string $table): bool
    {
        $dialect = MigrationDialect::fromConnection($connection);
        if ($dialect === MigrationDialect::Mysql) {
            $count = $connection->fetchOne(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table',
                ['table' => $table],
            );
        } else {
            $count = $connection->fetchOne(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = :schema AND table_name = :table',
                ['schema' => 'public', 'table' => $table],
            );
        }

        if (!is_int($count) && !(is_string($count) && ctype_digit($count))) {
            throw new SetupException('表存在性查询结果非法');
        }

        return (int) $count > 0;
    }

    /** @return array{driver: string, database: string, host: string, port: int} */
    private static function databaseIdentity(Connection $connection): array
    {
        $params = $connection->getParams();

        return [
            'driver' => MigrationDialect::fromConnection($connection)->value,
            'database' => $params['dbname'] ?? '',
            'host' => $params['host'] ?? '',
            'port' => $params['port'] ?? 0,
        ];
    }

    /** @param array<string, mixed> $manifest */
    private static function writeManifest(string $file, array $manifest): void
    {
        $parent = dirname($file);
        if (!is_dir($parent) && !mkdir($parent, 0700, true) && !is_dir($parent)) {
            throw new SetupException('无法创建回滚清单目录：' . $parent);
        }
        $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json) || file_put_contents($file, $json . "\n", LOCK_EX) === false) {
            throw new SetupException('回滚清单写入失败：' . $file);
        }
        chmod($file, 0600);
    }

    /** @return array<string, mixed> */
    private static function readManifest(string $file): array
    {
        $json = file_get_contents($file);
        if (!is_string($json)) {
            throw new SetupException('回滚清单不可读：' . $file);
        }
        $manifest = json_decode($json, true);
        if (!is_array($manifest) || ($manifest['format'] ?? null) !== 1 || !is_string($manifest['state'] ?? null)) {
            throw new SetupException('回滚清单格式非法');
        }

        $normalized = [];
        foreach ($manifest as $key => $value) {
            if (!is_string($key)) {
                throw new SetupException('回滚清单顶层键非法');
            }
            $normalized[$key] = $value;
        }

        return $normalized;
    }

    /** @param mixed $section */
    private static function manifestString(mixed $section, string $key): string
    {
        if (!is_array($section) || !is_string($section[$key] ?? null)) {
            throw new SetupException('回滚清单字段缺失：' . $key);
        }

        return $section[$key];
    }

    private static function printUsage(): void
    {
        echo <<<'TXT'
用法：php server/bin/upgrade.php [选项]
  --dsn=pgsql://user:pass@host:5432/db   数据库连接串（也支持 mysql://）
  --version=1.0.1                        目标版本；缺省在当前补丁号上加 1
  --backup-dir=<目录>                    备份与回滚清单目录，默认 server/runtime/upgrade
  --migrations=<目录>                    默认 server/database/migrations
  --check-only                           只校验工作区、版本与待执行迁移

回滚：
  php server/bin/upgrade.php --rollback=<rollback-manifest.json> --dsn=<同一数据库>

TXT;
    }
}
