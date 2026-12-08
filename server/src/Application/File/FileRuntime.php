<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\File;

use Sandadmin\Domain\File\FileActorProvider;
use Sandadmin\Domain\File\UnavailableFileActorProvider;
use Sandadmin\Domain\File\UnavailableUsageAccess;
use Sandadmin\Domain\File\UsageAccess;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\PluginConnectionIdentity;
use Sandadmin\Infra\Db\Connection\PluginExecutionEntrypoint;
use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Infra\File\FinfoMimeSniffer;
use Sandadmin\Infra\File\LocalFileStorage;
use Sandadmin\Infra\File\PdoCleanupQueue;
use Sandadmin\Infra\File\PdoFileRepository;
use Sandadmin\Infra\Idempotency\PdoIdempotencyStore;
use Sandadmin\Infra\Log\RequestScope;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\PluginRegistry;

/**
 * 文件子系统的运行时装配：配置、存储、仓储、服务与各接缝实现。
 * 数据库连接由命名连接注册表按进程复用；仓储当前的 PDO 接缝不改写。
 * 鉴权身份与引用方鉴权在底座（#56/#59）合入前使用默认拒绝实现。
 */
final readonly class FileRuntime
{
    public function __construct(
        public UploadService $uploads,
        public FileService $files,
        public UsageService $usages,
        public UsageAccess $usageAccess,
        public FileActorProvider $actors,
        private ?ConnectionRegistry $registry = null,
        private ?PluginRegistry $plugins = null,
        private ?PluginExecutionCatalog $executionCatalog = null,
    ) {
    }

    public static function fromWebman(): ?self
    {
        if (!function_exists('config') || !function_exists('runtime_path')) {
            return null;
        }
        $fileConfig = config('file');
        $registry = ConnectionRegistry::fromWebman();
        if (!is_array($fileConfig) || !$registry instanceof ConnectionRegistry) {
            return null;
        }
        try {
            return self::fromRegistry(
                $registry,
                $fileConfig,
                null,
                PluginExecutionCatalog::fromDefaultFile(self::resolvePluginFileUsages($fileConfig)),
            );
        } catch (\Throwable $exception) {
            error_log('file 运行时初始化失败 ' . $exception::class . ': ' . $exception->getMessage());

            return null;
        }
    }

    /**
     * @param array<array-key, mixed> $fileConfig
     */
    public static function fromRegistry(
        ConnectionRegistry $registry,
        array $fileConfig,
        ?PluginRegistry $plugins = null,
        ?PluginExecutionCatalog $executionCatalog = null,
    ): self {
        $config = StorageConfig::fromArray(self::stringKeyed($fileConfig));
        $database = $registry->hostDatabase();
        $resolvedPlugins = $plugins;
        if ($resolvedPlugins === null && !$registry->hasPluginScope()) {
            $resolvedPlugins = new DbalPluginRegistry($database->dbal());
        }
        $registry->resolvePluginScope($resolvedPlugins);
        $pdo = $database->pdo();
        $storage = LocalFileStorage::open($config->root);
        $repository = new PdoFileRepository($pdo);
        $cleanup = new PdoCleanupQueue($pdo);
        $idempotency = new PdoIdempotencyStore($pdo);
        $service = new FileService($repository, $storage, $cleanup, $idempotency);

        return new self(
            uploads: new UploadService(
                $storage,
                $repository,
                $config,
                new FinfoMimeSniffer(),
                new BoundedCopier(),
                $idempotency,
            ),
            files: $service,
            usages: new UsageService($repository),
            usageAccess: new UnavailableUsageAccess(),
            actors: new UnavailableFileActorProvider(),
            registry: $registry,
            plugins: $resolvedPlugins,
            executionCatalog: $executionCatalog,
        );
    }

    /**
     * 文件入口插件调度：插件主体只按宿主登记的文件用途绑定反查。
     *
     * @template T
     * @param callable(PluginConnectionIdentity, ConnectionRegistry): T $handler
     * @return T
     */
    public function dispatchPluginFileUsage(string $usageKey, callable $handler, ?string $requestId = null): mixed
    {
        if (!$this->registry instanceof ConnectionRegistry) {
            throw new ConnectionAccessException('文件运行时未绑定连接注册表，不能签发插件连接身份');
        }
        $catalog = $this->executionCatalog ?? PluginExecutionCatalog::empty();
        $pluginCode = $catalog->pluginForFileUsage($usageKey);
        $trustedHandler = $catalog->fileUsageHandler($usageKey);
        if ($pluginCode === null || $trustedHandler === null) {
            throw new ConnectionAccessException('插件文件用途未在宿主注册主体绑定，禁止进入执行上下文');
        }
        if (!$catalog->matchesFileUsageHandler($usageKey, $handler)) {
            throw new ConnectionAccessException('插件文件用途回调与宿主注册处理器不一致，禁止进入执行上下文');
        }
        $registry = $this->registry;
        $scope = $registry->resolvePluginScope($this->plugins);
        $requestScope = new RequestScope();
        $boundRequest = $requestId !== null && $requestId !== '';
        $registry->beginUse();
        if ($boundRequest) {
            $requestScope->bind($requestId);
        }
        $primaryError = null;
        try {
            return $scope->dispatch(
                $pluginCode,
                PluginExecutionEntrypoint::File,
                static function (PluginConnectionIdentity $identity) use ($trustedHandler, $registry): mixed {
                    $closure = $trustedHandler instanceof \Closure ? $trustedHandler : \Closure::fromCallable($trustedHandler);

                    return $closure->__invoke($identity, $registry);
                },
            );
        } catch (\Throwable $error) {
            $primaryError = $error;
            throw $error;
        } finally {
            try {
                $registry->assertNoTransactions();
            } catch (\Throwable $cleanupError) {
                if (!$primaryError instanceof \Throwable) {
                    throw $cleanupError;
                }
            } finally {
                if ($boundRequest) {
                    $requestScope->clear();
                }
            }
        }
    }

    /**
     * 宿主文件配置里的插件用途绑定表；键非法或不是数组时不静默降级为空表。
     *
     * @param array<array-key, mixed> $fileConfig
     * @return array<array-key, mixed>
     */
    private static function resolvePluginFileUsages(array $fileConfig): array
    {
        $bindings = $fileConfig['plugin_file_usages'] ?? [];
        if (!is_array($bindings)) {
            throw new ConnectionAccessException('宿主插件文件用途绑定表形状非法');
        }

        return $bindings;
    }

    /**
     * @param array<array-key, mixed> $config
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $config): array
    {
        $result = [];
        foreach ($config as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
