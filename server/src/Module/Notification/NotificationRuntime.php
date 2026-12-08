<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Notification;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Query\CursorCodec;
use Sandadmin\Module\Announcement\AnnouncementActorProvider;
// SAND-DEV-BEGIN
use Sandadmin\Module\Announcement\DevAnnouncementActorProvider;
// SAND-DEV-END
use Sandadmin\Module\Announcement\UnavailableAnnouncementActorProvider;

/** 消息中心装配。操作人与公告共用开发登录解析。 */
final readonly class NotificationRuntime
{
    public function __construct(
        public NotificationRepository $inbox,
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

            return new self(
                new NotificationRepository($connection, self::cursorCodec()),
                self::actorProvider($connection),
            );
        } catch (\Throwable $exception) {
            error_log('消息中心初始化失败 ' . $exception::class . ': ' . $exception->getMessage());

            return null;
        }
    }

    /** 游标密钥只从环境读取；缺失时不影响旧分页，请求游标模式才明确报错。 */
    private static function cursorCodec(): ?CursorCodec
    {
        $encoded = getenv('DB_CURSOR_HMAC_KEY');
        if (!is_string($encoded) || trim($encoded) === '') {
            return null;
        }
        try {
            return CursorCodec::fromBase64(trim($encoded));
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    // 哨兵块里的身份提供方只存在于开发构建，发布打包时整段剔除。
    private static function actorProvider(Connection $connection): AnnouncementActorProvider
    {
        // SAND-DEV-BEGIN
        if (class_exists(DevAnnouncementActorProvider::class)) {
            return new DevAnnouncementActorProvider($connection);
        }
        // SAND-DEV-END

        return new UnavailableAnnouncementActorProvider();
    }
}
