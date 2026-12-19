<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\sandadmin\app\command;

use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Module\Auth\AdminInitializer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('sand:init-admin', '初始化首个后台管理员账号')]
final class SandInitAdminCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('username', null, InputOption::VALUE_REQUIRED, '管理员登录账号', 'admin');
        $this->addOption('password', null, InputOption::VALUE_REQUIRED, '管理员密码；缺省时随机生成并只打印一次');
        $this->addOption('phone', null, InputOption::VALUE_REQUIRED, '管理员手机号', '13900001111');
        $this->addUsage('--username=admin --password=请换成强密码 --phone=13900001111');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $username = $input->getOption('username');
        $password = $input->getOption('password');
        $phone = $input->getOption('phone');
        $username = is_string($username) ? trim($username) : 'admin';
        $phone = is_string($phone) ? trim($phone) : '13900001111';
        $generated = !is_string($password) || $password === '';
        $password = $generated ? AdminInitializer::generatePassword() : $password;

        try {
            $registry = ConnectionRegistry::fromWebman();
            if (!$registry instanceof ConnectionRegistry) {
                $output->writeln('<error>数据库配置不可用，请先检查 server/.env。</error>');

                return Command::FAILURE;
            }
            $result = (new AdminInitializer($registry->host()))->initialize($username, $password, $phone);
        } catch (\Throwable $error) {
            $output->writeln('<error>初始化管理员失败：' . $error->getMessage() . '</error>');

            return Command::FAILURE;
        }

        if (!$result['created']) {
            $existing = $result['existing_username'];
            $name = is_string($existing) && $existing !== '' ? $existing : '已有账号';
            $output->writeln('<info>系统里已有可用管理员（' . $name . '），未改动任何账号或密码。</info>');

            return Command::SUCCESS;
        }

        $output->writeln('<info>管理员初始化完成。</info>');
        $output->writeln('登录账号：' . $username);
        if ($generated) {
            $output->writeln('初始密码：' . $password);
            $output->writeln('<comment>初始密码只显示这一次，请立即保存；再次执行本命令不会覆盖密码。</comment>');
        }

        return Command::SUCCESS;
    }
}
