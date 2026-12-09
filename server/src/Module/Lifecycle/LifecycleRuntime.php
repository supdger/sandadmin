<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Lifecycle;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;

/** 生命周期详情 Webman 装配。 */
final readonly class LifecycleRuntime
{
    public function __construct(
        public LifecycleRepository $requests,
        public LifecycleActorProvider $actors,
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

            return new self(
                new LifecycleRepository($connection),
                self::actorProvider($connection),
            );
        } catch (\Throwable $exception) {
            error_log('生命周期运行时初始化失败 ' . $exception::class . ': ' . $exception->getMessage());

            return null;
        }
    }

    // 哨兵块里的身份提供方只存在于开发构建，发布打包时整段剔除。
    private static function actorProvider(Connection $connection): LifecycleActorProvider
    {
        // SAND-DEV-BEGIN
        if (class_exists(DevLifecycleActorProvider::class)) {
            return new DevLifecycleActorProvider($connection);
        }
        // SAND-DEV-END

        return new UnavailableLifecycleActorProvider();
    }
}
