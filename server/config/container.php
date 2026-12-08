<?php

declare(strict_types=1);

/**
 * This file is part of webman.
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the MIT-LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @author    walkor<walkor@workerman.net>
 * @copyright walkor<walkor@workerman.net>
 * @link      http://www.workerman.net/
 * @license   http://www.opensource.org/licenses/mit-license.php MIT License
 */

$container = new Webman\Container;

// 进程级数据库连接账本：config/container.php 在 worker 启动后才装载，
// 容器实例不跨进程共享；对象只在首次取库时按活动驱动建立本进程连接。
$definitions = [
    Sandadmin\Infra\Db\ProcessDatabase::class => static function (): Sandadmin\Infra\Db\ProcessDatabase {
        $database = null;
        $default = config('database.default');
        if (is_string($default) && $default !== '') {
            $candidate = config('database.connections.' . $default);
            $database = is_array($candidate) ? $candidate : null;
        }
        if (!is_array($database)) {
            $database = config('database.connections.pgsql');
        }
        if (!is_array($database)) {
            throw new RuntimeException('数据库配置缺失');
        }

        return new Sandadmin\Infra\Db\ProcessDatabase($database);
    },
];

// 审计运行时只在 worker 内首次取用时装配；落库连接是本进程业务连接之外的独立物理连接，缓冲不跨进程共享。
$definitions[Sandadmin\Infra\Audit\AuditRuntime::class] = static function (Psr\Container\ContainerInterface $container): Sandadmin\Infra\Audit\AuditRuntime {
    $auditConfig = Sandadmin\Application\Audit\AuditConfig::fromConfig();
    $auditDatabase = null;
    $connectionFactory = static function () use ($container, &$auditDatabase): Doctrine\DBAL\Connection {
        if (!$auditDatabase instanceof Sandadmin\Infra\Db\ProcessDatabase) {
            $database = $container->get(Sandadmin\Infra\Db\ProcessDatabase::class);
            if (!$database instanceof Sandadmin\Infra\Db\ProcessDatabase) {
                throw new RuntimeException('ProcessDatabase 容器实例类型非法');
            }
            $auditDatabase = $database->independent();
        }
        // 每个审计批次是一个独立执行单元；只在批次边界重验/重建，绝不中途切换物理连接。
        $auditDatabase->beginUse();

        return $auditDatabase->dbal();
    };

    return Sandadmin\Infra\Audit\AuditRuntimeFactory::createLazy(
        $connectionFactory,
        $auditConfig->batchSize,
        $auditConfig->maxBuffered,
        $auditConfig->maxBufferedBytes,
        $auditConfig->flushSeconds,
        $auditConfig->shutdownSweepSeconds,
        $auditConfig->shutdownReportSeconds,
    );
};

// 业务模块只依赖窄 recorder 端口；worker 生命周期仍由 AuditRuntime 统一 flush。
$definitions[Sandadmin\Domain\Audit\AuditRecorder::class] = static function (Psr\Container\ContainerInterface $container): Sandadmin\Domain\Audit\AuditRecorder {
    $runtime = $container->get(Sandadmin\Infra\Audit\AuditRuntime::class);
    if (!$runtime instanceof Sandadmin\Infra\Audit\AuditRuntime) {
        throw new RuntimeException('AuditRuntime 容器实例类型非法');
    }

    return $runtime->recorder;
};

$container->addDefinitions($definitions);

return $container;
