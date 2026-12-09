<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Notification;

use Sandadmin\Application\Error\ErrorText;

/**
 * 站内通知投递引擎：模板查找 → 安全渲染 → 定向解析 → 批量落地。
 * 引擎自身无请求态、无静态缓存，可在 webman 常驻进程内共享。
 */
final readonly class NotificationDeliveryEngine
{
    public function __construct(
        private NotificationTemplateRegistry $templates,
        private NotificationTemplateRenderer $renderer,
        private NotificationRecipientResolver $recipients,
        private NotificationDeliveryStore $store,
    ) {
    }

    /** @return array{recipients: int, delivered: int, text: string, link: ?string} */
    public function deliver(NotificationDeliveryRequest $request): array
    {
        if (!$this->templates->isFrozen()) {
            throw NotificationException::invalid(['template_code' => [ErrorText::detail('notification_template_registry_not_frozen')]]);
        }
        $template = $this->templates->get($request->templateCode);
        $rendered = $this->renderer->render($template, $request->variables);
        $userIds = $this->recipients->resolve($request->target);
        $delivered = $this->store->insertMany(
            $userIds,
            $template->code,
            $rendered['text'],
            $rendered['link'],
        );

        return [
            'recipients' => count($userIds),
            'delivered' => $delivered,
            'text' => $rendered['text'],
            'link' => $rendered['link'],
        ];
    }
}
