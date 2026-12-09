<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Notification;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\File\UploadCompletionListener;
use Sandadmin\Domain\File\UploadSession;
use Sandadmin\Domain\File\UploadSessionState;

/** 文件上传完成站内信；只发给本次上传人，链接固定落在文件管理页。 */
final readonly class UploadCompletionNotifier implements UploadCompletionListener
{
    public const TEMPLATE_CODE = 'file.upload_completed';

    private const NAME_LIMIT = 240;

    public function __construct(private NotificationDeliveryEngine $delivery)
    {
    }

    public static function template(): NotificationTemplate
    {
        return new NotificationTemplate(self::TEMPLATE_CODE, ErrorText::detail('notification_upload_complete'), '/data/file');
    }

    public function notifyCompleted(UploadSession $session): void
    {
        if ($session->state !== UploadSessionState::Completed || $session->fileId === null) {
            return;
        }
        $this->delivery->deliver(new NotificationDeliveryRequest(
            self::TEMPLATE_CODE,
            NotificationTarget::users($session->uploaderId),
            [
                'file_name' => mb_strlen($session->originalName) > self::NAME_LIMIT
                    ? mb_substr($session->originalName, 0, self::NAME_LIMIT - 1) . '…'
                    : $session->originalName,
                'file_id' => (string) $session->fileId,
            ],
        ));
    }
}
