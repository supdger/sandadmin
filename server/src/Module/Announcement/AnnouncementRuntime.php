<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Announcement;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Auth\PdoAuthenticator;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Idempotency\PdoIdempotencyStore;

/** 公告模块 Webman 装配：连接、仓储、服务、幂等存储一次构建。 */
final readonly class AnnouncementRuntime
{
    public function __construct(
        public AnnouncementService $service,
        public AnnouncementActorProvider $actors,
    ) {
    }

    public static function fromWebman(): ?self
    {
        if (!function_exists('config')) {
            return null;
        }
        try {
            $registry = ConnectionRegistry::fromWebman();
            if (!$registry instanceof ConnectionRegistry) {
                return null;
            }
            $connection = $registry->host();
            $pdo = self::nativePdo($connection);
            $repository = new AnnouncementRepository($connection);
            $idempotency = null;
            try {
                if ($pdo instanceof \PDO) {
                    $idempotency = new PdoIdempotencyStore($pdo);
                }
            } catch (\Throwable) {
                // 幂等表不可用时退化为不记录，接口照常工作
            }

            return new self(
                new AnnouncementService($repository, new AnnouncementAuditWriter($connection), $idempotency),
                self::actorProvider($connection, $pdo),
            );
        } catch (\Throwable $exception) {
            error_log('公告运行时初始化失败 ' . $exception::class . ': ' . $exception->getMessage());

            return null;
        }
    }

    private static function nativePdo(Connection $connection): ?\PDO
    {
        try {
            $native = $connection->getNativeConnection();

            return $native instanceof \PDO ? $native : null;
        } catch (\Throwable) {
            return null;
        }
    }

    // 哨兵块里的开发身份优先链只存在于开发构建，发布打包时整段剔除。
    private static function actorProvider(Connection $connection, ?\PDO $pdo): AnnouncementActorProvider
    {
        $session = $pdo instanceof \PDO
            ? new SessionAnnouncementActorProvider(new PdoAuthenticator($pdo), $connection)
            : new UnavailableAnnouncementActorProvider();
        // SAND-DEV-BEGIN
        if (class_exists(DevAnnouncementActorProvider::class)) {
            return new DevAnnouncementActorProvider($connection, $session);
        }
        // SAND-DEV-END

        return $session;
    }
}
