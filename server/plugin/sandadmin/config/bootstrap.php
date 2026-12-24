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

return [
    // 先冻结数据库执行装配：ExecutionAssemblyGuard 内部先验签并挂载装配代次，
    // 再把同一代次的执行目录冻进连接注册表；缺失或预绑证据一律拒启。
    Sandadmin\Bootstrap\ExecutionAssemblyGuard::class,
    // 冻结后立刻执行：生产环境开启 debug 时拒绝启动（安全 P0-F4）。
    Sandadmin\Bootstrap\ProductionDebugGuard::class,
    // 契约生成物与源一致性守卫：不一致 fail-closed 拒启；装配挂载同代次幂等复核。
    Sandadmin\Bootstrap\ContractIntegrityGuard::class,
    // 弱密码命中表：进程启动载入一次 + 生产缺失拒启自检（C-18）。
    Sandadmin\Bootstrap\WeakPasswordGuard::class,
    // 日志留存下限自检：通道 retention.days 低于类别下限即拒绝启动（T-4/N9/X5）。
    Sandadmin\Bootstrap\LogRetentionGuard::class,
    // A-5：生产环境未配置 security.site_origin 即拒绝启动。
    Sandadmin\Bootstrap\SiteOriginGuard::class,
    // C7：按 file.instances 判定本地盘文件存储能否启动；生产多副本或任意环境非法值拒启。
    Sandadmin\Bootstrap\FileStorageGuard::class,
    // 发号器节点配置自检：节点号不在部署号段内或回拨阈值缺失即拒绝启动（v4 J-3）。
    Sandadmin\Bootstrap\IdGeneratorGuard::class,
    // 存量编号策略启动装配：leased 证据绑定物理目标、发行版、floor、writer 清单与排干证明。
    Sandadmin\Bootstrap\LegacyIdGuard::class,
    // 常驻进程运行配置 schema 自检 + 内存水位回收定时器（3i P2）。
    Sandadmin\Bootstrap\RuntimeConfigGuard::class,
    // 未安装实例启动时生成一次性安装令牌，已安装实例清理残留令牌。
    Sandadmin\Bootstrap\SetupTokenGuard::class,
];
