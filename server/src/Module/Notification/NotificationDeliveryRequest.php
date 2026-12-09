<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Notification;

use Sandadmin\Application\Error\ErrorText;

/** 一次模板投递请求；变量在构造期收敛为字符串数组。 */
final readonly class NotificationDeliveryRequest
{
    /** @var array<string, string> */
    public array $variables;

    /**
     * @param array<array-key, mixed> $variables
     */
    public function __construct(
        public string $templateCode,
        public NotificationTarget $target,
        array $variables = [],
    ) {
        if (preg_match('/\A[a-z][a-z0-9._-]{1,63}\z/', $this->templateCode) !== 1) {
            throw NotificationException::invalid(['template_code' => [ErrorText::detail('notification_template_code_invalid')]]);
        }
        $clean = [];
        foreach ($variables as $name => $value) {
            if (!is_string($name) || preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $name) !== 1 || !is_string($value)) {
                throw NotificationException::invalid(['variables' => [ErrorText::detail('notification_template_variables_invalid')]]);
            }
            $clean[$name] = $value;
        }
        $this->variables = $clean;
    }
}
