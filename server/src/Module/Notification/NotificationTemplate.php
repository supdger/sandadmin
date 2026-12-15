<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Notification;

use Sandadmin\Application\Error\ErrorText;

/** 站内通知模板；模板与变量名只能使用登记的白名单形态。 */
final readonly class NotificationTemplate
{
    private const CODE_PATTERN = '/\A[a-z][a-z0-9._-]{1,63}\z/';

    public function __construct(
        public string $code,
        public string $textTemplate,
        public ?string $linkTemplate = null,
    ) {
        if (preg_match(self::CODE_PATTERN, $this->code) !== 1) {
            throw NotificationException::invalid(['template_code' => [ErrorText::detail('notification_template_code_invalid')]]);
        }
        if ($this->textTemplate === '' || mb_strlen($this->textTemplate) > 255) {
            throw NotificationException::invalid(['template' => [ErrorText::detail('notification_template_content_invalid')]]);
        }
    }
}
