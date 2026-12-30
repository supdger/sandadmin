<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\sandadmin\app\command;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Module\Auth\AdminInitializer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('sand:reconcile-admin', '对账内置管理角色权限')]
final class SandReconcileAdminCommand extends Command
{
    public function __construct(private readonly ?Connection $connection = null)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $connection = $this->connection;
            if (!$connection instanceof Connection) {
                $registry = ConnectionRegistry::fromWebman();
                if (!$registry instanceof ConnectionRegistry) {
                    $output->writeln('<error>数据库配置不可用，请先检查 server/.env。</error>');

                    return Command::FAILURE;
                }
                $connection = $registry->host();
            }
            (new AdminInitializer($connection))->reconcileAuditorPermissions();
        } catch (\Throwable $error) {
            $output->writeln('<error>内置管理角色权限对账失败：' . $error->getMessage() . '</error>');

            return Command::FAILURE;
        }

        $output->writeln('<info>内置管理角色权限对账完成。</info>');

        return Command::SUCCESS;
    }
}
