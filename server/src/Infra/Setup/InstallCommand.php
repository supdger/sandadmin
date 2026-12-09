<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Setup;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Migration\ManualRecoveryPoint;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationCommand;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationRunner;

/**
 * 一键安装 CLI。副作用顺序固定：预检 → 安装锁 → 迁移 → 首位超级管理员
 * → .env → 完成锁；任一步失败都保留锁，防止半成品被重复覆盖。
 */
final class InstallCommand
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
            return self::run($options, $serverRoot);
        } catch (SetupException $error) {
            fwrite(STDERR, '安装失败：' . $error->getMessage() . "\n");
            return 1;
        } catch (\Throwable $error) {
            fwrite(STDERR, '安装失败：' . $error->getMessage() . "\n");
            return 1;
        }
    }

    /** @param array<string, string|bool> $options */
    public static function run(array $options, string $serverRoot): int
    {
        $checkOnly = CliOptions::hasFlag($options, 'check-only');
        $databaseUrl = SetupConnector::resolveDatabaseUrl($options);
        $redisUrl = SetupConnector::resolveRedisUrl($options);
        $envFile = CliOptions::readText($options, 'env-file') ?? $serverRoot . '/.env';
        $lockFile = CliOptions::readText($options, 'lock-file') ?? $serverRoot . '/runtime/install.lock';
        $version = CliOptions::readText($options, 'version') ?? '1.0.0';

        $checks = SetupPreflight::run($serverRoot, $databaseUrl, $redisUrl, $envFile, $lockFile);
        foreach ($checks as $check) {
            echo ($check['ok'] ? 'PASS ' : 'FAIL ') . $check['name'] . '：' . $check['detail'] . "\n";
        }
        SetupPreflight::assertPassed($checks);

        $connection = SetupConnector::connectDatabase($databaseUrl);
        try {
            $lock = new InstallLock($lockFile);
            $installedState = self::readInstallState($connection);
            if ($lock->exists() || $installedState !== null) {
                $state = $installedState ?? 'lock_file';
                echo '安装状态：已安装或安装未完成（' . $state . "）\n";
                if (!$checkOnly) {
                    throw new SetupException('检测到已有安装，拒绝重复覆盖；只检查请加 --check-only');
                }
                return 0;
            }
            if ($checkOnly) {
                echo "PASS 检查模式结束：未安装，未写入任何文件\n";
                return 0;
            }

            $admin = self::readAdmin($options);
            $passwordWasGenerated = self::passwordGenerated($options);
            $password = self::readPassword($options);
            PasswordPolicy::assertStrong($password, PasswordPolicy::loadWeakPasswords($serverRoot));

            $lock->acquire($version);
            try {
                self::migrate($connection, $serverRoot, $options);
                self::createAdministrator($connection, $admin, $password, $version);
                self::writeEnvironment($serverRoot, $envFile, $databaseUrl, $redisUrl);
                $lock->complete($version, [
                    'database_driver' => MigrationDialect::fromConnection($connection)->value,
                    'admin_username' => $admin['username'],
                ]);
            } catch (\Throwable $error) {
                throw new SetupException(
                    $error->getMessage() . '；安装锁已保留，请先核对数据库半成品状态再人工处理：' . $lockFile,
                    0,
                    $error,
                );
            }
        } finally {
            $connection->close();
        }

        echo "PASS 数据库迁移完成\n";
        echo 'PASS 首位超级管理员已创建：' . $admin['username'] . "（管理员，首次登录必须绑定 TOTP 双因素）\n";
        echo 'PASS 配置已写入：' . $envFile . "（0600）\n";
        echo 'PASS 安装锁已写入：' . $lockFile . "\n";
        if ($passwordWasGenerated) {
            echo "初始管理员密码（只显示一次，请立即保存）：" . $password . "\n";
        }
        echo "OK 安装完成\n";

        return 0;
    }

    /** @param array<string, string|bool> $options */
    private static function migrate(Connection $connection, string $serverRoot, array $options): void
    {
        $baseDir = CliOptions::readText($options, 'migrations') ?? $serverRoot . '/database/migrations';
        $dir = MigrationCommand::resolveMigrationsDir($baseDir, MigrationDialect::fromConnection($connection));
        $catalog = MigrationCatalog::load(['host' => $dir]);
        $point = new ManualRecoveryPoint('install-' . gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(4)));
        $runner = new MigrationRunner($connection, $catalog, $point, 'install-cli');
        $report = $runner->upgrade();
        if ($report['executed'] === []) {
            echo "PASS 没有待执行迁移\n";
            return;
        }
        foreach ($report['executed'] as $item) {
            echo 'PASS 迁移 ' . $item['version'] . ' 完成（' . $item['execution_ms'] . "ms）\n";
        }
    }

    /**
     * @param array{username: string, phone: string, nickname: string, email: ?string} $admin
     */
    private static function createAdministrator(Connection $connection, array $admin, string $password, string $version): void
    {
        self::assertAdmin($admin);
        $dialect = SqlDialect::fromConnection($connection);
        $hash = password_hash($password, PASSWORD_ARGON2ID);

        $connection->beginTransaction();
        try {
            $dept = $dialect->insertAndReturn(
                $connection,
                'INSERT INTO sand_system_dept (parent_id, name, sort, status) VALUES (NULL, :name, 0, 1)',
                ['name' => '总部'],
                'sand_system_dept',
                ['id'],
            );
            $deptId = self::readId($dept, 'dept');
            $role = $dialect->insertAndReturn(
                $connection,
                'INSERT INTO sand_system_role (name, code, data_scope, is_system, is_super, status)'
                . ' VALUES (:name, :code, \'all\', :system, :super, 1)',
                [
                    'name' => '超级管理员',
                    'code' => 'super_admin',
                    'system' => (int) $dialect->booleanValue(true),
                    'super' => (int) $dialect->booleanValue(true),
                ],
                'sand_system_role',
                ['id'],
            );
            $roleId = self::readId($role, 'role');
            $user = $dialect->insertAndReturn(
                $connection,
                'INSERT INTO sand_system_user (username, phone, nickname, email, dept_id, password_hash,'
                . ' password_policy_tier, must_change_password, is_super, is_admin, status)'
                . ' VALUES (:username, :phone, :nickname, :email, :dept, :hash, \'admin\','
                . ' :must_change, :super, :admin, 1)',
                [
                    'username' => $admin['username'],
                    'phone' => $admin['phone'],
                    'nickname' => $admin['nickname'],
                    'email' => $admin['email'],
                    'dept' => $deptId,
                    'hash' => $hash,
                    'must_change' => (int) $dialect->booleanValue(false),
                    'super' => (int) $dialect->booleanValue(true),
                    'admin' => (int) $dialect->booleanValue(true),
                ],
                'sand_system_user',
                ['id'],
            );
            $userId = self::readId($user, 'user');
            $connection->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $roleId]);
            $connection->executeStatement(
                'UPDATE sand_system_dept SET leader_id = :user WHERE id = :dept',
                ['user' => $userId, 'dept' => $deptId],
            );
            $dialect->insertAndReturn(
                $connection,
                'INSERT INTO sand_system_installation (id, host_version, setup_state, setup_complete_time)'
                . ' VALUES (:id, :version, \'completed\', CURRENT_TIMESTAMP)',
                ['id' => 1, 'version' => $version],
                'sand_system_installation',
                ['id'],
            );
            $connection->commit();
        } catch (\Throwable $error) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $error;
        }
    }

    /**
     * @param array<string, string|bool> $options
     * @return array{username: string, phone: string, nickname: string, email: ?string}
     */
    private static function readAdmin(array $options): array
    {
        return [
            'username' => CliOptions::readText($options, 'admin-username') ?? 'admin',
            'phone' => CliOptions::requireText($options, 'admin-phone'),
            'nickname' => CliOptions::readText($options, 'admin-nickname') ?? '系统管理员',
            'email' => CliOptions::readText($options, 'admin-email'),
        ];
    }

    /** @param array<string, string|bool> $options */
    private static function passwordGenerated(array $options): bool
    {
        $password = CliOptions::readText($options, 'admin-password');
        if (is_string($password) && $password !== '') {
            return false;
        }
        $fromEnv = getenv('SAND_ADMIN_PASSWORD');

        return !is_string($fromEnv) || $fromEnv === '';
    }

    /** @param array<string, string|bool> $options */
    private static function readPassword(array $options): string
    {
        $password = CliOptions::readText($options, 'admin-password');
        if (is_string($password) && $password !== '') {
            return $password;
        }
        $fromEnv = getenv('SAND_ADMIN_PASSWORD');
        if (is_string($fromEnv) && $fromEnv !== '') {
            return $fromEnv;
        }

        return PasswordPolicy::generate();
    }

    /** @param array{username: string, phone: string, nickname: string, email: ?string} $admin */
    private static function assertAdmin(array $admin): void
    {
        if (preg_match('/^[A-Za-z0-9_]{4,20}$/', $admin['username']) !== 1) {
            throw new SetupException('管理员登录名要 4 到 20 位字母、数字或下划线');
        }
        if (preg_match('/^1[0-9]{10}$/', $admin['phone']) !== 1) {
            throw new SetupException('管理员手机号要 11 位且以 1 开头');
        }
        if (mb_strlen($admin['nickname']) < 1 || mb_strlen($admin['nickname']) > 20) {
            throw new SetupException('管理员姓名要 1 到 20 个字符');
        }
        if ($admin['email'] !== null && preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $admin['email']) !== 1) {
            throw new SetupException('管理员邮箱格式不正确');
        }
    }

    private static function writeEnvironment(string $serverRoot, string $envFile, string $databaseUrl, string $redisUrl): void
    {
        $database = SetupConnector::readDatabaseEnv($databaseUrl);
        $redis = SetupConnector::readRedisSettings($redisUrl);
        EnvFileWriter::write($serverRoot . '/.env.example', $envFile, [
            'DB_TYPE' => $database['type'],
            'DB_HOST' => $database['host'],
            'DB_PORT' => (string) $database['port'],
            'DB_NAME' => $database['name'],
            'DB_USER' => $database['user'],
            'DB_PASSWORD' => $database['password'],
            'REDIS_HOST' => $redis['host'],
            'REDIS_PORT' => (string) $redis['port'],
            'REDIS_PASSWORD' => $redis['password'],
            'REDIS_DB' => (string) $redis['database'],
            'SAND_SESSION_KEY' => bin2hex(random_bytes(32)),
            'SAND_CRYPTO_KEY' => 'v1=' . base64_encode(random_bytes(32)),
        ]);
    }

    private static function readInstallState(Connection $connection): ?string
    {
        $dialect = SqlDialect::fromConnection($connection);
        if ($dialect->isMysql()) {
            $exists = $connection->fetchOne(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table',
                ['table' => 'sand_system_installation'],
            );
        } else {
            $exists = $connection->fetchOne(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = :schema AND table_name = :table',
                ['schema' => 'public', 'table' => 'sand_system_installation'],
            );
        }
        if (!is_int($exists) && !(is_string($exists) && ctype_digit($exists))) {
            throw new SetupException('安装状态查询结果非法');
        }
        if ((int) $exists === 0) {
            return null;
        }
        $state = $connection->fetchOne('SELECT setup_state FROM sand_system_installation WHERE id = 1');

        return is_string($state) ? $state : 'unknown';
    }

    /** @param array<string, mixed> $row */
    private static function readId(array $row, string $label): int
    {
        $value = $row['id'] ?? null;
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new SetupException($label . ' 插入后未取到编号');
        }

        return (int) $value;
    }

    private static function printUsage(): void
    {
        echo <<<'TXT'
用法：php server/bin/install.php [选项]
  --dsn=pgsql://user:pass@host:5432/db   数据库连接串（也支持 mysql://）
  --redis=redis://host:6379/0            Redis 连接串
  --admin-username=admin                 首位超级管理员登录名
  --admin-phone=<11位手机号>            管理员手机号（必填）
  --admin-password=<密码>                不传则生成一次性初始密码
  --env-file=<路径>                      默认 server/.env
  --lock-file=<路径>                     默认 server/runtime/install.lock
  --migrations=<目录>                    默认 server/database/migrations
  --version=1.0.0                        写入安装记录的宿主版本
  --check-only                           只做预检与安装状态检查，不写文件不改库

TXT;
    }
}
