<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Db\Connection\NamedMigrationConnectionProvider;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Migration\Exception\MigrationBusyException;
use Sandadmin\Infra\Migration\Exception\MigrationConsistencyException;
use Sandadmin\Infra\Migration\Exception\MigrationException;
use Sandadmin\Infra\Migration\Exception\MigrationFailedException;

/**
 * 迁移执行器 CLI（bin/migrate.php）：迁移只走 CLI，不开 HTTP。
 * 连接目标只从显式 --connection 或 --dsn 取；二者互斥，绝不从默认连接或 DB_* 隐式猜测。
 * 退出码：0 成功；2 用法错误；3 锁被占用；4 半成品库；5 迁移执行失败；1 其他错误。
 */
final class MigrationCommand
{
    /**
     * @param list<string> $argv
     */
    public static function main(array $argv, string $serverRoot): int
    {
        self::bootstrapCli($serverRoot);
        $command = $argv[1] ?? '';
        $options = self::options(array_slice($argv, 2));
        if (!in_array($command, ['up', 'down', 'status'], true)) {
            self::usage();

            return 2;
        }

        $hasDsn = isset($options['dsn']) && $options['dsn'] !== '';
        $hasConnection = isset($options['connection']) && $options['connection'] !== '';
        if ($hasDsn === $hasConnection) {
            fwrite(STDERR, "迁移连接必须显式二选一：--connection=<名称> 或 --dsn=<连接串>；二者互斥且不得省略\n");

            return 2;
        }
        if (self::isProduction() && $hasDsn) {
            fwrite(STDERR, "生产环境正式迁移必须走已登记 --connection；--dsn 仅限隔离测试/恢复演练\n");

            return 2;
        }
        if ($command === 'down' && self::isProduction()) {
            fwrite(STDERR, "生产环境禁止执行迁移 down：回退只切上一版制品并按恢复点/备份恢复\n");

            return 2;
        }

        try {
            $session = self::connection($options);
            $conn = $session['connection'];
            try {
                $baseDir = $options['migrations'] ?? $serverRoot . '/database/migrations';
                $dir = self::resolveMigrationsDir($baseDir, MigrationDialect::fromConnection($conn));
                $catalog = MigrationCatalog::load(['host' => $dir]);
                $actor = getenv('SAND_MIGRATION_ACTOR');
                $actor = is_string($actor) && $actor !== '' ? $actor : (get_current_user() ?: 'cli');
                $recovery = isset($options['recovery-point'])
                    ? new ManualRecoveryPoint($options['recovery-point'])
                    : self::emptyRecovery();

                $runner = new MigrationRunner($conn, $catalog, $recovery, $actor);

                if ($command === 'status') {
                    return self::status($runner);
                }
                if (!isset($options['recovery-point'])) {
                    fwrite(STDERR, "up/down 必须带 --recovery-point=<位点>：拿不到可用恢复点拒绝迁移\n");

                    return 2;
                }
                if ($command === 'up') {
                    $to = $options['to'] ?? null;
                    $report = $runner->upgrade($to);
                    self::printReport('升级', $report);

                    return 0;
                }
                $to = $options['to'] ?? null;
                if ($to === null) {
                    fwrite(STDERR, "down 必须带 --to=<版本>\n");

                    return 2;
                }
                $namespace = $options['namespace'] ?? 'host';
                $report = $runner->downgrade($namespace, $to);
                self::printReport('回退', $report);

            } finally {
                $provider = $session['provider'];
                if ($provider instanceof NamedMigrationConnectionProvider) {
                    $provider->closeConnection($conn);
                } else {
                    $conn->close();
                }
            }
            return 0;
        } catch (MigrationBusyException $error) {
            fwrite(STDERR, $error->getMessage() . "\n");

            return 3;
        } catch (MigrationConsistencyException $error) {
            fwrite(STDERR, $error->getMessage() . "\n");

            return 4;
        } catch (MigrationFailedException $error) {
            fwrite(STDERR, $error->getMessage() . "\n");

            return 5;
        } catch (\Throwable $error) {
            fwrite(STDERR, '迁移执行失败：' . $error->getMessage() . "\n");

            return 1;
        }
    }

    /** 迁移 CLI 与 HTTP 进程同为独立引导：先读 .env，再装 config，生产防护和 --connection 才看得到真实配置。 */
    private static function bootstrapCli(string $serverRoot): void
    {
        self::loadEnvFile($serverRoot . DIRECTORY_SEPARATOR . '.env');
        // gssencmode.php 是 server 发行内固定文件；路径不用变量拼，保持 TypePHP 可静态确定。
        require_once dirname(__DIR__, 3) . '/support/gssencmode.php';
        $configPath = $serverRoot . DIRECTORY_SEPARATOR . 'config';
        if (is_dir($configPath) && class_exists(\Webman\Config::class)) {
            \Webman\Config::load($configPath, ['route', 'container']);
        }
    }

    /** 只补进程里尚不存在的变量；外部显式环境优先于 .env。 */
    private static function loadEnvFile(string $file): void
    {
        if (!is_file($file)) {
            return;
        }
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value, " \t\"'");
            if ($key !== '' && getenv($key) === false) {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }
    }

    /**
     * @param list<string> $args
     * @return array<string, string>
     */
    private static function options(array $args): array
    {
        $options = [];
        foreach ($args as $arg) {
            if (preg_match('/^--([a-z0-9\-]+)(?:=(.*))?$/', $arg, $match) !== 1) {
                continue;
            }
            $options[$match[1]] = $match[2] ?? '';
        }

        return $options;
    }

    /**
     * @param array<string, string> $options
     * @return array{connection: Connection, provider: NamedMigrationConnectionProvider|null}
     */
    private static function connection(array $options): array
    {
        if (isset($options['dsn']) && $options['dsn'] !== '') {
            return ['connection' => DriverManager::getConnection(DatabaseUrlParser::parse($options['dsn'])), 'provider' => null];
        }
        $name = $options['connection'] ?? '';
        $databaseConfig = function_exists('config') ? config('database') : null;
        if (!is_array($databaseConfig)) {
            throw new MigrationException('database 配置缺失，无法解析迁移连接');
        }

        $provider = NamedMigrationConnectionProvider::fromDatabaseConfig($databaseConfig);

        return ['connection' => $provider->forMigration($name), 'provider' => $provider];
    }

    private static function isProduction(): bool
    {
        $environment = getenv('APP_ENV');
        if (!is_string($environment) || trim($environment) === '') {
            $raw = $_ENV['APP_ENV'] ?? null;
            $environment = is_string($raw) ? $raw : '';
        }
        $environment = strtolower(trim($environment));

        return in_array($environment, ['production', 'prod'], true);
    }

    /**
     * 按平台选迁移目录：PG 已发布文件在迁移目录根部；MySQL 对等文件在同名
     * mysql/ 子目录，不存在则明确报错。自定义 --migrations 目录走同一规则。
     */
    public static function resolveMigrationsDir(string $baseDir, MigrationDialect $dialect): string
    {
        if ($dialect === MigrationDialect::Postgres) {
            return $baseDir;
        }
        $mysqlDir = rtrim($baseDir, '/') . '/mysql';
        if (!is_dir($mysqlDir)) {
            throw new MigrationException(
                "MySQL 迁移目录不存在：{$mysqlDir}"
                . '（MySQL 对等迁移文件须放在迁移目录的 mysql/ 子目录）'
            );
        }

        return $mysqlDir;
    }

    private static function status(MigrationRunner $runner): int
    {
        $status = $runner->status();
        if ($status['rows'] === []) {
            echo "账本为空\n";
        }
        foreach ($status['rows'] as $row) {
            echo implode(' ', [
                $row->namespace,
                $row->version,
                $row->direction,
                $row->status,
                $row->filename,
                "release={$row->releaseVersion}",
                "by={$row->appliedBy}",
                "{$row->executionMs}ms",
            ]) . "\n";
        }
        if ($status['pending'] !== []) {
            echo '待执行：' . implode(', ', array_map(
                static fn (MigrationFile $file): string => $file->namespace . '/' . $file->version,
                $status['pending'],
            )) . "\n";
        }

        return 0;
    }

    /**
     * @param array{recovery_point: string, executed: list<array{namespace: string, version: string, execution_ms: int}>} $report
     */
    private static function printReport(string $label, array $report): void
    {
        if ($report['executed'] === []) {
            echo "无待执行迁移\n";

            return;
        }
        echo "恢复点：{$report['recovery_point']}\n";
        foreach ($report['executed'] as $item) {
            echo "{$label} {$item['namespace']}/{$item['version']} 完成 {$item['execution_ms']}ms\n";
        }
    }

    private static function emptyRecovery(): RecoveryPointProvider
    {
        return new ManualRecoveryPoint('');
    }

    private static function usage(): void
    {
        fwrite(STDERR, <<<'TXT'
            用法：php bin/migrate.php <命令> [选项]
              status                          打印账本与待执行清单
              up [--to=0007]                  按命名空间+版本顺序执行未应用迁移
              down --to=0003 [--namespace=host]  倒序执行 .down.sql 回退到目标版本（含）
            选项：
              --connection=<名称>               已登记迁移连接（当前为 default）；配置缺失即失败，
                                                 绝不回落运行账号或 database.default
              --dsn=<scheme://u:p@host:port/db>  仅限隔离测试/恢复演练的显式连接串；与 --connection 互斥
              --migrations=<dir>              迁移目录，默认 server/database/migrations；
                                              MySQL 使用该目录下的 mysql/ 子目录，缺失则报错
              --recovery-point=<ref>          up/down 必填：恢复点位点（快照号/PITR/测试标识），空值拒绝执行
            退出码：0 成功；2 用法；3 锁被占用；4 半成品库；5 迁移失败；1 其他
            TXT);
    }
}
