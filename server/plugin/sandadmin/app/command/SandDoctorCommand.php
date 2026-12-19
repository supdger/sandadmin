<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\sandadmin\app\command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('sand:doctor', '安装前环境预检')]
final class SandDoctorCommand extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $failures = 0;
        $failures += $this->check(
            $output,
            'PHP 版本',
            version_compare(PHP_VERSION, '8.4.0', '>='),
            '当前是 ' . PHP_VERSION . '。请安装 PHP 8.4 或更新版本，再用同一个 php 命令重试。',
        );

        $missing = [];
        foreach (['fileinfo', 'mbstring', 'pdo', 'openssl'] as $extension) {
            if (!extension_loaded($extension)) {
                $missing[] = $extension;
            }
        }
        if (!extension_loaded('pdo_pgsql') && !extension_loaded('pdo_mysql')) {
            $missing[] = 'pdo_pgsql 或 pdo_mysql 至少一个';
        }
        $failures += $this->check(
            $output,
            'PHP 扩展',
            $missing === [],
            '缺少：' . implode('、', $missing) . '。请用系统包管理器装好扩展后重启终端再试。',
        );

        $runtime = InstallEnvironment::serverRoot() . '/runtime';
        $runtimeOk = $this->probeWritableDirectory($runtime);
        $failures += $this->check(
            $output,
            'runtime 写入权限',
            $runtimeOk,
            '请执行：mkdir -p ' . $runtime . ' && chmod -R u+rwX ' . $runtime . '，并确认启动服务的系统用户对 server/runtime 有写权限。',
        );

        $envFile = InstallEnvironment::envPath();
        $envExists = is_file($envFile);
        $env = $envExists ? InstallEnvironment::parseEnvFile($envFile) : [];
        $failures += $this->check(
            $output,
            '.env 文件',
            $envExists,
            '还没有 server/.env。请先运行：php webman sand:install。不要开放网页安装页面。',
        );

        if ($envExists) {
            $problems = InstallEnvironment::envProblems($env);
            $failures += $this->check(
                $output,
                '.env 关键项',
                $problems === [],
                implode('；', $problems) . '。请编辑 server/.env 修正后重跑 php webman sand:doctor。',
            );
            if ($problems === []) {
                $failures += $this->checkDatabase($output, $env);
            }
        }

        $port = (int) ($env['SANDADMIN_SERVER_PORT'] ?? InstallEnvironment::DEFAULT_PORT);
        if ($port <= 0) {
            $port = InstallEnvironment::DEFAULT_PORT;
        }
        $portAvailable = InstallEnvironment::portAvailable($port);
        if ($portAvailable === null) {
            $failures += $this->check(
                $output,
                '端口 ' . $port . ' 可用',
                false,
                '当前 PHP 缺少 sockets 扩展，无法检测端口。请安装 php-sockets 后重跑预检。',
            );
        } else {
            $failures += $this->check(
                $output,
                '端口 ' . $port . ' 可用',
                $portAvailable,
                '端口被占用。若 SandAdmin 已在运行，这是正常现象；否则请停止占用进程，或在 server/.env 改 SANDADMIN_SERVER_PORT 后重试。',
            );
        }

        if ($failures > 0) {
            $output->writeln('<error>预检未通过：先按上面的中文提示逐项修好，再继续安装或启动。</error>');
            return Command::FAILURE;
        }

        $output->writeln('<info>预检通过：可以执行 php webman sand:install 或启动服务。</info>');
        return Command::SUCCESS;
    }

    private function check(OutputInterface $output, string $label, bool $ok, string $advice): int
    {
        if ($ok) {
            $output->writeln('PASS ' . $label);
            return 0;
        }
        $output->writeln('<error>FAIL ' . $label . '</error>');
        $output->writeln('  处理：' . $advice);
        return 1;
    }

    /** @param array<string, string> $env */
    private function checkDatabase(OutputInterface $output, array $env): int
    {
        try {
            $pdo = InstallEnvironment::connectDatabase($env);
            $pdo->query('SELECT 1');
            $version = $pdo->getAttribute(\PDO::ATTR_SERVER_VERSION);
            $driver = InstallEnvironment::normalizeDbType($env['DB_TYPE'] ?? 'pgsql');
            $minimum = $driver === 'mysql' ? '8.4.0' : '15.0.0';
            $versionText = is_string($version) ? $version : '';
            if ($versionText !== '' && version_compare($versionText, $minimum, '<')) {
                return $this->check(
                    $output,
                    '数据库连接与版本',
                    false,
                    '数据库版本过低（当前 ' . $versionText . '）。PostgreSQL 要 15+，MySQL 要 8.4+；请换受支持版本。',
                );
            }
            return $this->check($output, '数据库连接与版本', true, '');
        } catch (\Throwable $error) {
            return $this->check(
                $output,
                '数据库连接与版本',
                false,
                '连不上数据库：' . $error->getMessage() . '。请核对 DB_HOST/DB_PORT/DB_NAME/DB_USER/DB_PASSWORD，确认数据库已启动且账号能登录；本检查 2 秒内失败，不会挂死。',
            );
        }
    }

    private function probeWritableDirectory(string $dir): bool
    {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }
        $file = $dir . '/.doctor-write-' . getmypid();
        $written = @file_put_contents($file, 'ok');
        if ($written === false) {
            return false;
        }
        @unlink($file);
        return true;
    }
}
