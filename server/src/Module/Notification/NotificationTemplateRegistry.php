<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Notification;

use Sandadmin\Application\Error\ErrorText;

/**
 * 通知模板注册表。启动期 register，装配完成 freeze；冻结后不可变，
 * webman 常驻进程内只读共享，不携带任何请求态。
 */
final class NotificationTemplateRegistry
{
    /** @var array<string, NotificationTemplate> */
    private array $templates = [];

    private bool $frozen = false;

    public function register(NotificationTemplate $template): void
    {
        if ($this->frozen) {
            throw NotificationException::invalid(['template_code' => [ErrorText::detail('notification_template_registry_frozen')]]);
        }
        if (isset($this->templates[$template->code])) {
            throw NotificationException::invalid(['template_code' => [ErrorText::detail('notification_template_code_duplicate')]]);
        }
        $this->templates[$template->code] = $template;
    }

    public function freeze(): void
    {
        $this->frozen = true;
    }

    public function get(string $code): NotificationTemplate
    {
        $template = $this->templates[$code] ?? null;
        if (!$template instanceof NotificationTemplate) {
            throw NotificationException::notFound();
        }

        return $template;
    }

    public function isFrozen(): bool
    {
        return $this->frozen;
    }
}
