<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** 提示词模板显式注册表；同名不同版本并存，不允许覆盖已注册版本。 */
final class AiTemplateRegistry
{
    /** @var array<string, array<int, AiTemplate>> */
    private array $templates = [];

    public function register(AiTemplate $template): void
    {
        if (isset($this->templates[$template->name][$template->version])) {
            throw new \InvalidArgumentException('提示词模板版本重复登记');
        }
        $this->templates[$template->name][$template->version] = $template;
        ksort($this->templates[$template->name]);
    }

    public function get(string $name, int $version): AiTemplate
    {
        $template = $this->templates[$name][$version] ?? null;
        if (!$template instanceof AiTemplate) {
            throw new AiException('提示词模板版本未登记', 'AI_TEMPLATE_UNKNOWN');
        }

        return $template;
    }

    public function latest(string $name): AiTemplate
    {
        $versions = $this->templates[$name] ?? null;
        if (!is_array($versions) || $versions === []) {
            throw new AiException('提示词模板未登记', 'AI_TEMPLATE_UNKNOWN');
        }

        return $versions[array_key_last($versions)];
    }
}
