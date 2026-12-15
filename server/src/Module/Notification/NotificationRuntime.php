<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Notification;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Auth\PdoAuthenticator;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Query\CursorCodec;
use Sandadmin\Module\Announcement\AnnouncementActorProvider;
// SAND-DEV-BEGIN
use Sandadmin\Module\Announcement\DevAnnouncementActorProvider;
// SAND-DEV-END
use Sandadmin\Module\Announcement\SessionAnnouncementActorProvider;
use Sandadmin\Module\Announcement\UnavailableAnnouncementActorProvider;

/** 消息中心装配。操作人与公告共用同一条正式会话身份链。 */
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
        try {
            $registry = ConnectionRegistry::fromWebman();
            if (!$registry instanceof ConnectionRegistry) {
                return null;
            }
            $connection = $registry->host();
            $inbox = new NotificationRepository($connection, self::cursorCodec());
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
                self::actorProvider($connection, self::nativePdo($connection)),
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
