<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Bootstrap;

use RuntimeException;
use Sandadmin\Contract\AssemblyRuntime;
use Sandadmin\Contract\Build\AssemblyPluginSetProvider;
use Sandadmin\Contract\Build\AssemblyPublisher;
use Sandadmin\Contract\Build\AssemblyVerification;
use Sandadmin\Contract\GeneratedIntegrity;
use Sandadmin\Infra\AssemblyConfig;
use Sandadmin\Infra\BuildKind;
use Sandadmin\Module\Setup\SetupService;
use Webman\Bootstrap;

/**
 * 契约产物与不可变 assembly 启动守卫。
 * 编译制品必须有 current.json、受信 Ed25519 签名、权威插件集合和宿主文件摘要；
 * 验证通过后把同一装配代次挂进进程，后续路由与执行目录不再重读指针。
 */
final class ContractIntegrityGuard implements Bootstrap
{
    public static function start(mixed $worker): void
    {
        try {
            if (AssemblyRuntime::current() === null) {
                self::mountAssembly();
            }
            GeneratedIntegrity::assert(base_path());
        } catch (RuntimeException $error) {
            // bootstrap 异常会让进程退出；先把原因打到 stderr 再抛
            Stderr::write('[contract] ' . $error->getMessage() . PHP_EOL);
            throw $error;
        }
    }

    /**
     * 校验并挂载当前 Worker 的装配代次。ExecutionAssemblyGuard 冻结执行目录前
     * 必须先走这一步；本守卫稍后重复执行时同代次幂等、不同代次拒启。
     */
    public static function mountAssembly(): void
    {
        $serverRoot = base_path();
        $compiled = BuildKind::compiled();
        $defaultRoot = AssemblyPublisher::defaultRoot($serverRoot);
        $defaultPointer = AssemblyPublisher::pointerFile($defaultRoot);
        $pointerEnv = getenv('SAND_ASSEMBLY_POINTER');
        $requireEnv = getenv('SAND_ASSEMBLY_REQUIRED');

        $pointerFile = null;
        if (is_string($pointerEnv) && $pointerEnv !== '') {
            $pointerFile = $pointerEnv;
        } elseif ($compiled || $requireEnv === '1' || $requireEnv === 'true' || is_file($defaultPointer)) {
            $pointerFile = $defaultPointer;
        }

        if ($pointerFile === null) {
            return;
        }
        if ($compiled && !is_file($pointerFile)) {
            throw new RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 生产装配缺少激活指针 current.json');
        }
        if ($compiled && str_replace('\\', '/', $pointerFile) !== str_replace('\\', '/', $defaultPointer)) {
            throw new RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 生产装配只允许随包默认指针位置');
        }
        if ($compiled) {
            $defaultRootReal = realpath($defaultRoot);
            if (!is_string($defaultRootReal) || str_replace('\\', '/', $defaultRootReal) !== str_replace('\\', '/', $defaultRoot)) {
                throw new RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 生产装配根目录缺失或含符号链接');
            }
        }
        $trustEnv = getenv('SAND_ASSEMBLY_TRUST_ROOT');
        $trustFile = is_string($trustEnv) && $trustEnv !== ''
            ? $trustEnv
            : ($compiled ? $serverRoot . '/plugin/sandadmin/config/package-trust-root.json' : null);
        if ($compiled && ($trustFile === null || !is_file($trustFile))) {
            throw new RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 生产装配缺少签名受信配置');
        }

        $workerCount = config('process.webman.count', 1);
        $maxEnv = getenv('SAND_DB_TOTAL_CONNECTIONS');
        $maxConnections = is_string($maxEnv) && ctype_digit($maxEnv) && (int) $maxEnv > 0 ? (int) $maxEnv : null;
        $snapshot = AssemblyConfig::snapshot();
        if ($snapshot !== null) {
            // 主进程已冻结装配代次：重载和 Worker 补建必须严格绑定同一代次，绝不按当前指针混装新代次。
            $pointerMatchesSnapshot = true;
            if (is_file($pointerFile)) {
                try {
                    $activePointer = AssemblyPublisher::readPointer($pointerFile);
                    $pointerMatchesSnapshot = ($activePointer['release_id'] ?? null) === $snapshot->releaseId;
                } catch (\Throwable) {
                    $pointerMatchesSnapshot = true;
                }
            }
            $expectedPlugins = ($compiled && $pointerMatchesSnapshot) ? self::expectedPlugins($serverRoot) : null;
            $verification = new AssemblyVerification(
                trustFile: $trustFile,
                expectedPlugins: $expectedPlugins,
                requireSignature: $compiled,
                expectedBuildKind: $compiled ? 'compiled' : null,
                maxConnections: $maxConnections,
                serverRoot: $serverRoot,
                workerProcesses: is_int($workerCount) && $workerCount > 0 ? $workerCount : 1,
                hostFileContents: $snapshot->fileContents,
            );
            AssemblyRuntime::mountFromSnapshot($snapshot, $verification);

            return;
        }

        $expectedPlugins = $compiled ? self::expectedPlugins($serverRoot) : null;
        $verification = new AssemblyVerification(
            trustFile: $trustFile,
            expectedPlugins: $expectedPlugins,
            requireSignature: $compiled,
            expectedBuildKind: $compiled ? 'compiled' : null,
            maxConnections: $maxConnections,
            serverRoot: $serverRoot,
            workerProcesses: is_int($workerCount) && $workerCount > 0 ? $workerCount : 1,
        );
        AssemblyRuntime::mount($pointerFile, $verification);
    }

    /**
     * 权威受管插件集合。首装前还没有任何配置/账本时，已签名制品声明的实例插件
     * 集合就是唯一权威；返回 null 表示不按外部账本另做集合比对。安装中断但
     * 账本已有可读插件时仍按账本防错配；数据库暂不可达不反噬首装。落安装锁后
     * 账本必须与装配逐项一致。
     *
     * @return list<string>|null
     */
    private static function expectedPlugins(string $serverRoot): ?array
    {
        $setup = new SetupService($serverRoot);
        if (!$setup->hasInstallLock()) {
            if (!$setup->hasExistingConfig()) {
                return null;
            }
            try {
                $plugins = AssemblyPluginSetProvider::installedPlugins(ledgerOptional: true);
            } catch (\Throwable) {
                // 未落安装锁时账本还不是完成态权威；数据库暂不可达不能反噬首装启动。
                return null;
            }

            return $plugins === [] ? null : $plugins;
        }

        return AssemblyPluginSetProvider::installedPlugins();
    }
}
