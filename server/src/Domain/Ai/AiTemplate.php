<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** 版本化提示词模板；变量只许 {{name}} 形状，禁用嵌套模板语法。 */
final readonly class AiTemplate
{
    /** @var list<string> */
    public array $variables;

    public function __construct(
        public string $name,
        public int $version,
        public string $template,
    ) {
        if (!preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $name)) {
            throw new \InvalidArgumentException('提示词模板名格式非法');
        }
        if ($version < 1) {
            throw new \InvalidArgumentException('提示词模板版本必须是正整数');
        }
        if ($template === '' || !mb_check_encoding($template, 'UTF-8')) {
            throw new \InvalidArgumentException('提示词模板必须是非空合法 UTF-8');
        }
        $withoutValid = preg_replace('/\{\{\s*[a-z][a-z0-9_]*\s*\}\}/', '', $template);
        if (is_string($withoutValid) && (str_contains($withoutValid, '{{') || str_contains($withoutValid, '}}'))) {
            throw new \InvalidArgumentException('提示词模板含非法或嵌套占位符');
        }
        preg_match_all('/\{\{\s*([a-z][a-z0-9_]*)\s*\}\}/', $template, $matches);
        $variables = [];
        foreach ($matches[1] as $variable) {
            if (!in_array($variable, $variables, true)) {
                $variables[] = $variable;
            }
        }
        $this->variables = $variables;
    }
}
