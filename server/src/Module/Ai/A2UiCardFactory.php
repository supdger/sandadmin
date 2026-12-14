<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Sandadmin\Application\Error\ErrorText;

/** 把工具结果做成 A2UI v1.0 只读卡片；内容经守门校验后才允许上 SSE。 */
final readonly class A2UiCardFactory
{
    public function __construct(private A2UiValidator $validator)
    {
    }

    /**
     * @param array<string, mixed> $output
     *
     * @return array<string, mixed>
     */
    public function toolCard(string $tool, array $output): array
    {
        $surface = 'tool-' . preg_replace('/[^a-z0-9-]/', '-', $tool);
        $summary = json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($summary)) {
            $summary = '{}';
        }
        if (mb_strlen($summary) > 2600) {
            $summary = mb_substr($summary, 0, 2597) . '...';
        }

        return $this->validator->sanitize([
            'version' => '1.0',
            'createSurface' => [
                'surfaceId' => $surface . '-' . bin2hex(random_bytes(8)),
                'catalogId' => 'https://a2ui.org/specification/v1_0/catalogs/basic/catalog.json',
                'components' => [
                    ['id' => 'root', 'component' => 'Card', 'child' => 'body'],
                    ['id' => 'body', 'component' => 'Column', 'children' => ['title', 'content', 'refresh']],
                    ['id' => 'title', 'component' => 'Text', 'text' => ErrorText::detail('ai_tool_card_title', ['tool' => $tool])],
                    ['id' => 'content', 'component' => 'Text', 'text' => $summary],
                    [
                        'id' => 'refresh',
                        'component' => 'Button',
                        'child' => 'refresh-label',
                        'variant' => 'default',
                        'action' => ['event' => ['name' => 'refresh', 'context' => ['tool' => $tool]]],
                    ],
                    ['id' => 'refresh-label', 'component' => 'Text', 'text' => ErrorText::detail('ai_tool_card_refresh')],
                ],
            ],
        ]);
    }
}
