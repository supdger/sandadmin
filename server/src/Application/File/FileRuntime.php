<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\File;

use Sandadmin\Application\File\Chunk\ChunkUploadPolicy;
use Sandadmin\Application\File\Chunk\ChunkUploadService;
use Sandadmin\Domain\File\FileActorProvider;
use Sandadmin\Domain\File\SecureObjectStorage;
use Sandadmin\Domain\File\UnavailableFileActorProvider;
use Sandadmin\Domain\File\UnavailableUsageAccess;
use Sandadmin\Domain\File\UsageAccess;
use Sandadmin\Infra\File\FinfoMimeSniffer;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\File\LocalFileStorage;
use Sandadmin\Infra\File\DbalUploadLedger;
use Sandadmin\Infra\File\PdoCleanupQueue;
use Sandadmin\Infra\File\PdoFileRepository;
use Sandadmin\Infra\File\TemporaryUrlSigner;
use Sandadmin\Infra\Idempotency\PdoIdempotencyStore;

/**
 * 文件子系统的运行时装配：配置、存储、仓储、服务与各接缝实现。
 * 数据库连接由 ProcessDatabase 按进程复用；CLI 场景仍可经 FileConnection
 * 建一次性连接。
 * 鉴权身份与引用方鉴权在底座（#56/#59）合入前使用默认拒绝实现。
 */
final readonly class FileRuntime
{
    public function __construct(
        public UploadService $uploads,
        public ChunkUploadService $chunks,
        public FileService $files,
        public SecureObjectStorage $objects,
        public ?TemporaryUrlSigner $urlSigner,
        public UsageService $usages,
        public UsageAccess $usageAccess,
        public FileActorProvider $actors,
    ) {
    }

    public static function fromWebman(): ?self
    {
        if (!function_exists('config') || !function_exists('runtime_path')) {
            return null;
        }
        $fileConfig = config('file');
        $database = ProcessDatabase::fromWebman();
        if (!is_array($fileConfig) || !$database instanceof ProcessDatabase) {
            return null;
        }
        try {
            $config = StorageConfig::fromArray(self::stringKeyed($fileConfig));
            $pdo = $database->pdo();
            $urlSecret = $fileConfig['url_secret'] ?? '';
            $signer = is_string($urlSecret) && strlen($urlSecret) >= 32 ? new TemporaryUrlSigner($urlSecret) : null;
            $storage = LocalFileStorage::open($config->root, 1, $signer);
            $repository = new PdoFileRepository($pdo);
            $cleanup = new PdoCleanupQueue($pdo);
            $idempotency = new PdoIdempotencyStore($pdo);
            $service = new FileService($repository, $storage, $cleanup, $idempotency);

            $sniffer = new FinfoMimeSniffer();
            $copier = new BoundedCopier();

            return new self(
                uploads: new UploadService(
                    $storage,
                    $repository,
                    $config,
                    $sniffer,
                    $copier,
                    $idempotency,
                ),
                chunks: new ChunkUploadService(
                    $storage,
                    new DbalUploadLedger($database->dbal()),
                    $repository,
                    new ChunkUploadPolicy(
                        maxBytes: $config->maxBytes,
                        allowedMimeTypes: $config->allowedMimeTypes,
                        allowedExtensions: $config->allowedExtensions,
                    ),
                    $copier,
                    $sniffer,
                    new FileSignatureValidator(),
                ),
                files: $service,
                objects: $storage,
                urlSigner: $signer,
                usages: new UsageService($repository),
                usageAccess: new UnavailableUsageAccess(),
                actors: new UnavailableFileActorProvider(),
            );
        } catch (\Throwable $exception) {
            error_log('file 运行时初始化失败 ' . $exception::class . ': ' . $exception->getMessage());

            return null;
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
