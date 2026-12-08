<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** 严格变量渲染：缺变量、多变量、模板分隔符注入与控制字符一律拒绝。 */
final readonly class AiPromptRenderer
{
    private const VARIABLE_MAX_LENGTH = 8000;

    /**
     * @param array<string, string|int|float|bool> $variables
     */
    public function render(AiTemplate $template, array $variables): AiRenderedPrompt
    {
        $missing = array_values(array_diff($template->variables, array_keys($variables)));
        $extra = array_values(array_diff(array_keys($variables), $template->variables));
        if ($missing !== [] || $extra !== []) {
            throw new AiException('提示词变量集合与模板声明不一致', 'AI_TEMPLATE_VARIABLES');
        }
        $values = [];
        foreach ($variables as $name => $value) {
            $text = $this->cleanValue($name, $value);
            $values[$name] = $text;
        }
        $content = preg_replace_callback(
            '/\{\{\s*([a-z][a-z0-9_]*)\s*\}\}/',
            static function (array $match) use ($values): string {
                $name = $match[1];
                return isset($values[$name]) ? $values[$name] : '';
            },
            $template->template,
        );
        if (!is_string($content) || $content === '') {
            throw new AiException('提示词渲染结果为空', 'AI_TEMPLATE_RENDER');
        }

        return new AiRenderedPrompt($template->name, $template->version, $content);
    }

    private function cleanValue(string $name, string|int|float|bool $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        $text = is_string($value) ? $value : (string) $value;
        if ($text === '' || mb_strlen($text) > self::VARIABLE_MAX_LENGTH) {
            throw new AiException('提示词变量长度非法：' . $name, 'AI_TEMPLATE_VALUE');
        }
        if (str_contains($text, '{{') || str_contains($text, '}}')) {
            throw new AiException('提示词变量不得携带模板分隔符', 'AI_TEMPLATE_VALUE');
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $text) === 1) {
            throw new AiException('提示词变量不得携带控制字符', 'AI_TEMPLATE_VALUE');
        }

        return $text;
    }
}
