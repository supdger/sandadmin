<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Notification;

use Sandadmin\Application\Error\ErrorText;

/**
 * 通知模板安全渲染：变量经 HTML 转义，链接变量单独 URL 编码；
 * 只做一轮替换，变量值里的花括号不会再被当模板执行，防模板注入。
 */
final class NotificationTemplateRenderer
{
    private const PLACEHOLDER_PATTERN = '/\{\{\s*([a-z][a-z0-9_]{0,31})\s*\}\}/';

    /**
     * @param array<string, string> $variables
     * @return array{text: string, link: ?string}
     */
    public function render(NotificationTemplate $template, array $variables): array
    {
        $text = $this->renderText($template->textTemplate, $variables);
        if ($text === '' || mb_strlen($text) > 255) {
            throw NotificationException::invalid(['text' => [ErrorText::detail('notification_content_length_invalid')]]);
        }
        $link = null;
        if ($template->linkTemplate !== null) {
            $link = $this->renderLink($template->linkTemplate, $variables);
        }

        return ['text' => $text, 'link' => $link];
    }

    /** @param array<string, string> $variables */
    private function renderText(string $template, array $variables): string
    {
        return $this->replace($template, $variables, false);
    }

    /** @param array<string, string> $variables */
    private function renderLink(string $template, array $variables): string
    {
        $link = $this->replace($template, $variables, true);
        if ($link === ''
            || mb_strlen($link) > 255
            || !str_starts_with($link, '/')
            || str_starts_with($link, '//')
            || str_contains($link, '\\')
            || preg_match('/%5c/i', $link) === 1
            || preg_match('/[\x00-\x20<>"\']/', $link) === 1
        ) {
            throw NotificationException::invalid(['link' => [ErrorText::detail('notification_link_invalid')]]);
        }

        return $link;
    }

    /**
     * @param array<string, string> $variables
     */
    private function replace(string $template, array $variables, bool $forLink): string
    {
        $stripped = preg_replace(self::PLACEHOLDER_PATTERN, '', $template);
        if (!is_string($stripped) || str_contains($stripped, '{{') || str_contains($stripped, '}}')) {
            throw NotificationException::invalid(['variables' => [ErrorText::detail('notification_template_variables_invalid')]]);
        }
        $missing = [];
        $result = preg_replace_callback(
            self::PLACEHOLDER_PATTERN,
            static function (array $match) use ($variables, $forLink, &$missing): string {
                $name = $match[1];
                $value = $variables[$name] ?? null;
                if (!is_string($value)) {
                    $missing[] = $name;

                    return '';
                }
                if (strpbrk($value, "\r\n\0") !== false) {
                    $missing[] = $name;

                    return '';
                }

                return $forLink ? rawurlencode($value) : htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            },
            $template,
        );
        if (!is_string($result) || $missing !== []) {
            throw NotificationException::invalid(['variables' => [ErrorText::detail('notification_template_variables_invalid')]]);
        }

        return $result;
    }
}
