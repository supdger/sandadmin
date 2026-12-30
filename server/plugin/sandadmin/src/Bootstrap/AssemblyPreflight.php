<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Bootstrap;

use Doctrine\DBAL\Connection;
use Sandadmin\Contract\AssemblyRuntime;
use Sandadmin\Infra\AssemblyConfig;
use Sandadmin\Infra\BuildKind;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Setup\SetupService;

/**
 * 候选制品接管流量前的只读预检：直接跑新版启动时的装配守卫，再核对插件账本与随包插件。
 * 必须在候选制品自己的独立进程里执行；抛出异常时调用方不得停服、切换制品或执行迁移。
 */
final class AssemblyPreflight
{
    /** @return array{release_id: string, plugins: list<string>} */
    public static function check(string $serverRoot): array
    {
        if (!BuildKind::compiledForHost($serverRoot)) {
            throw new \RuntimeException('候选制品不是 compiled 生产构建');
        }
        if (!KernelApp::mount($serverRoot, ['route']) || AssemblyConfig::snapshot() === null) {
            throw new \RuntimeException('候选制品没有启用随包签名装配');
        }

        // 启动守卫在未落安装锁时会容忍数据库不可达；升级前必须先读到账本，读不到就停在这里。
        $setup = new SetupService($serverRoot);
        $connection = $setup->hasInstallLock() || $setup->hasExistingConfig() ? self::connect() : null;
        $installed = $connection === null ? [] : self::installedVersions($connection, !$setup->hasInstallLock());

        ExecutionAssemblyGuard::start(null);
        ContractIntegrityGuard::start(null);

        $runtime = AssemblyRuntime::current();
        if ($runtime === null) {
            throw new \RuntimeException('候选制品的签名装配未能挂载');
        }
        $versions = self::pluginVersions($runtime->manifest);
        foreach ($installed as $app => $version) {
            $candidate = $versions[$app] ?? null;
            if ($candidate !== null && version_compare($candidate, $version, '<')) {
                throw new \RuntimeException("候选制品的插件 {$app} 版本 {$candidate} 低于已安装的 {$version}，禁止降级");
            }
        }
        if ($connection !== null) {
            SetupService::assertBundledPluginSet($connection, $serverRoot, $runtime->manifest);
        }

        return ['release_id' => $runtime->releaseId(), 'plugins' => array_keys($versions)];
    }

    private static function connect(): Connection
    {
        $database = ProcessDatabase::fromWebman();
        if ($database === null) {
            throw new \RuntimeException('数据库运行配置不完整，无法核对插件账本');
        }

        try {
            return $database->dbal();
        } catch (\Throwable $error) {
            throw new \RuntimeException('插件账本不可读，请先确认数据库可连接', 0, $error);
        }
    }

    /**
     * @param bool $ledgerOptional 仅安装未落锁时使用：账本表还没建出来视为零插件
     * @return array<string, string>
     */
    private static function installedVersions(Connection $connection, bool $ledgerOptional): array
    {
        try {
            if ($ledgerOptional && !$connection->createSchemaManager()->tablesExist(['sand_system_plugin'])) {
                return [];
            }

            return (new DbalPluginRegistry($connection))->installedVersions();
        } catch (\Throwable $error) {
            throw new \RuntimeException('插件账本不可读，请先确认数据库可连接', 0, $error);
        }
    }

    /**
     * @param array<string, mixed> $manifest
     * @return array<string, string>
     */
    private static function pluginVersions(array $manifest): array
    {
        $versions = [];
        $declared = $manifest['plugin_versions'] ?? null;
        foreach (is_array($declared) ? $declared : [] as $app => $version) {
            if (is_string($app) && is_string($version)) {
                $versions[$app] = $version;
            }
        }
        ksort($versions, SORT_STRING);

        return $versions;
    }
}
