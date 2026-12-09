<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Notification;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Auth\PdoAuthenticator;
use Sandadmin\Infra\Db\DbalConnection;
use Sandadmin\Module\Announcement\AnnouncementActorProvider;
// SAND-DEV-BEGIN
use Sandadmin\Module\Announcement\DevAnnouncementActorProvider;
// SAND-DEV-END
use Sandadmin\Module\Announcement\SessionAnnouncementActorProvider;
use Sandadmin\Module\Announcement\UnavailableAnnouncementActorProvider;

/** 消息中心装配。操作人与公告共用开发登录解析。 */
final readonly class NotificationRuntime
{
    public function __construct(
        public NotificationRepository $inbox,
        public AnnouncementActorProvider $actors,
        public NotificationDeliveryEngine $delivery,
    ) {
    }

    /**
     * @param list<NotificationTemplate> $additionalTemplates 业务模块装配期追加的受信任模板
     */
    public static function fromWebman(array $additionalTemplates = []): ?self
    {
        if (!function_exists('config')) {
            return null;
        }
        $database = config('database.connections.pgsql');
        if (!is_array($database)) {
            return null;
        }
        try {
            $connection = DbalConnection::connection($database);

            $inbox = new NotificationRepository($connection);
            $templates = new NotificationTemplateRegistry();
            // 通用站内信模板是唯一内置入口；业务模板由业务模块在装配期显式传入，
            // 冻结后只读，webman 常驻进程内不累积请求态。
            $templates->register(new NotificationTemplate('system.notice', '{{ message }}'));
            foreach ($additionalTemplates as $template) {
                $templates->register($template);
            }
            $templates->freeze();

            return new self(
                $inbox,
                self::actorProvider($connection),
                new NotificationDeliveryEngine(
                    $templates,
                    new NotificationTemplateRenderer(),
                    new DbalRecipientResolver($connection),
                    $inbox,
                ),
            );
        } catch (\Throwable $exception) {
            error_log('消息中心初始化失败 ' . $exception::class . ': ' . $exception->getMessage());

            return null;
        }
    }

    // 哨兵块里的身份提供方只存在于开发构建，发布打包时整段剔除。
    private static function actorProvider(Connection $connection): AnnouncementActorProvider
    {
        $session = self::sessionProvider($connection);
        // SAND-DEV-BEGIN
        if (class_exists(DevAnnouncementActorProvider::class)) {
            return new DevAnnouncementActorProvider($connection, $session);
        }
        // SAND-DEV-END

        return $session ?? new UnavailableAnnouncementActorProvider();
    }

    private static function sessionProvider(Connection $connection): ?SessionAnnouncementActorProvider
    {
        try {
            $pdo = $connection->getNativeConnection();
            if (!$pdo instanceof \PDO) {
                return null;
            }

            return new SessionAnnouncementActorProvider(new PdoAuthenticator($pdo), $connection);
        } catch (\Throwable) {
            return null;
        }
    }
}
