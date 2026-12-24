<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\File;

use Sandadmin\Domain\File\FileActorProvider;
use Sandadmin\Domain\File\UnavailableUsageAccess;
use Sandadmin\Domain\File\UsageAccess;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\PluginConnectionIdentity;
use Sandadmin\Application\Plugin\PluginAssemblyInitializer;
use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Infra\File\FinfoMimeSniffer;
use Sandadmin\Infra\File\LocalFileStorage;
use Sandadmin\Infra\File\PdoCleanupQueue;
use Sandadmin\Infra\File\PdoFileRepository;
use Sandadmin\Infra\Idempotency\PdoIdempotencyStore;
use Sandadmin\Http\PrincipalFactory;
use Sandadmin\Infra\Log\RequestScope;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\PluginRegistry;

/**
 * 文件子系统的运行时装配：配置、存储、仓储、服务与各接缝实现。
 * 数据库连接由命名连接注册表按进程复用；仓储当前的 PDO 接缝不改写。
 * 鉴权身份由内核会话/开发构建身份链解析；引用方鉴权仍默认拒绝。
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
        $fileConfig = config('plugin.sandadmin.file');
        $registry = ConnectionRegistry::fromWebman();
        if (!is_array($fileConfig) || !$registry instanceof ConnectionRegistry) {
            return null;
        }
        try {
            return self::fromRegistry(
                $registry,
                $fileConfig,
                null,
                PluginAssemblyInitializer::executionCatalog(),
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
        $executionCatalog = $registry->resolveExecutionCatalog($executionCatalog);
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
            actors: new PrincipalFileActorProvider(PrincipalFactory::create($database->dbal())),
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
            throw new ConnectionAccessException('file runtime is not bound to a connection registry');
        }
        $registry = $this->registry;
        // 手工装配（未走 fromRegistry）的运行时在此补冻结：本地登记表只是候选，
        // 与已冻结内容不一致当场拒绝，执行域内部只认注册表里的冻结实例。
        $catalog = $registry->resolveExecutionCatalog($this->executionCatalog) ?? PluginExecutionCatalog::empty();
        if (!$catalog->matchesFileUsageHandler($usageKey, $handler)) {
            throw new ConnectionAccessException('plugin file usage callback does not match the registered host handler');
        }
        $scope = $registry->resolvePluginScope($this->plugins);
        $requestScope = new RequestScope();
        $boundRequest = $requestId !== null && $requestId !== '';
        $registry->beginUse();
        if ($boundRequest) {
            $requestScope->bind($requestId);
        }
        $primaryError = null;
        try {
            return $scope->dispatchFileUsage($usageKey);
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
