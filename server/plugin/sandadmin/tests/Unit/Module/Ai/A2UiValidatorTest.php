<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Ai;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Ai\A2UiValidator;
use Sandadmin\Module\Ai\AiModuleException;

final class A2UiValidatorTest extends TestCase
{
    public function testValidCardPassesAndTextIsCleaned(): void
    {
        $validator = new A2UiValidator();
        $clean = $validator->sanitize([
            'version' => '1.0',
            'createSurface' => [
                'surfaceId' => 'tool-health',
                'catalogId' => 'https://a2ui.org/specification/v1_0/catalogs/basic/catalog.json',
                'components' => [
                    ['id' => 'root', 'component' => 'Card', 'child' => 'body'],
                    ['id' => 'body', 'component' => 'Column', 'children' => ['title']],
                    ['id' => 'title', 'component' => 'Text', 'text' => '<b>健康</b>'],
                ],
            ],
        ]);

        self::assertArrayHasKey('createSurface', $clean);
        $surface = $clean['createSurface'] ?? null;
        self::assertIsArray($surface);
        $components = $surface['components'] ?? null;
        self::assertIsArray($components);
        $texts = [];
        foreach ($components as $component) {
            self::assertIsArray($component);
            if (is_string($component['text'] ?? null)) {
                $texts[] = $component['text'];
            }
        }
        self::assertContains('健康', $texts);
    }

    public function testUnknownComponentIsRejected(): void
    {
        $this->expectException(AiModuleException::class);
        (new A2UiValidator())->sanitize([
            'version' => '1.0',
            'createSurface' => [
                'surfaceId' => 'evil',
                'components' => [
                    ['id' => 'root', 'component' => 'Iframe', 'src' => 'https://evil.example'],
                ],
            ],
        ]);
    }

    public function testUnknownFieldAndDangerousProtocolAreRejected(): void
    {
        $validator = new A2UiValidator();
        try {
            $validator->sanitize([
                'version' => '1.0',
                'createSurface' => [
                    'surfaceId' => 'evil',
                    'components' => [
                        ['id' => 'root', 'component' => 'Text', 'text' => 'x', 'onerror' => 'alert(1)'],
                    ],
                ],
            ]);
            self::fail('未知字段必须拒绝');
        } catch (AiModuleException) {
        }
        $this->expectException(AiModuleException::class);
        $validator->sanitize([
            'version' => '1.0',
            'createSurface' => [
                'surfaceId' => 'evil',
                'components' => [
                    ['id' => 'root', 'component' => 'Text', 'text' => 'javascript:alert(1)'],
                ],
            ],
        ]);
    }
    public function testNumericWeightPassesAndStringWeightIsRejected(): void
    {
        $validator = new A2UiValidator();
        $clean = $validator->sanitize([
            'version' => '1.0',
            'createSurface' => [
                'surfaceId' => 'weighted',
                'components' => [
                    ['id' => 'root', 'component' => 'Column', 'children' => ['text'], 'weight' => 1],
                    ['id' => 'text', 'component' => 'Text', 'text' => '占比'],
                ],
            ],
        ]);
        self::assertArrayHasKey('createSurface', $clean);
        try {
            $validator->sanitize([
                'version' => '1.0',
                'createSurface' => [
                    'surfaceId' => 'weighted-bad',
                    'components' => [
                        ['id' => 'root', 'component' => 'Column', 'children' => ['text'], 'weight' => '1'],
                        ['id' => 'text', 'component' => 'Text', 'text' => '占比'],
                    ],
                ],
            ]);
            self::fail('weight 必须是数字');
        } catch (AiModuleException $error) {
            self::assertInstanceOf(AiModuleException::class, $error);
        }
    }
    public function testInteractiveButtonPassesAndBrokenReferencesAreRejected(): void
    {
        $validator = new A2UiValidator();
        $clean = $validator->sanitize([
            'version' => '1.0',
            'createSurface' => [
                'surfaceId' => 'interactive',
                'components' => [
                    ['id' => 'root', 'component' => 'Card', 'child' => 'button'],
                    [
                        'id' => 'button',
                        'component' => 'Button',
                        'child' => 'label',
                        'variant' => 'primary',
                        'action' => ['event' => ['name' => 'refresh', 'context' => ['source' => 'card']]],
                    ],
                    ['id' => 'label', 'component' => 'Text', 'text' => '刷新'],
                ],
            ],
        ]);
        self::assertArrayHasKey('createSurface', $clean);
        foreach ([
            [
                ['id' => 'root', 'component' => 'Card', 'child' => 'missing'],
            ],
            [
                ['id' => 'root', 'component' => 'Card', 'child' => 'copy'],
                ['id' => 'copy', 'component' => 'Text', 'text' => '一'],
                ['id' => 'copy', 'component' => 'Text', 'text' => '二'],
            ],
        ] as $components) {
            try {
                $validator->sanitize([
                    'version' => '1.0',
                    'createSurface' => ['surfaceId' => 'broken', 'components' => $components],
                ]);
                self::fail('悬空或重复组件引用必须拒绝');
            } catch (AiModuleException $error) {
                self::assertInstanceOf(AiModuleException::class, $error);
            }
        }
    }

    public function testCyclicAndTooDeepComponentGraphsAreRejected(): void
    {
        $validator = new A2UiValidator();
        $cyclic = [
            ['id' => 'one', 'component' => 'Card', 'child' => 'two'],
            ['id' => 'two', 'component' => 'Card', 'child' => 'one'],
        ];
        try {
            $validator->sanitize(['version' => '1.0', 'createSurface' => ['surfaceId' => 'cycle', 'components' => $cyclic]]);
            self::fail('循环组件引用必须拒绝');
        } catch (AiModuleException $error) {
            self::assertInstanceOf(AiModuleException::class, $error);
        }

        $deep = [];
        for ($index = 0; $index < 9; $index++) {
            $deep[] = ['id' => 'node' . $index, 'component' => 'Card', 'child' => 'node' . ($index + 1)];
        }
        $deep[] = ['id' => 'node9', 'component' => 'Text', 'text' => '太深'];
        $this->expectException(AiModuleException::class);
        $validator->sanitize(['version' => '1.0', 'createSurface' => ['surfaceId' => 'deep', 'components' => $deep]]);
    }

    public function testUnsafeCatalogAndPrototypeKeysAreRejected(): void
    {
        $validator = new A2UiValidator();
        try {
            $validator->sanitize([
                'version' => '1.0',
                'createSurface' => ['surfaceId' => 'evil', 'catalogId' => 'javascript:alert(1)'],
            ]);
            self::fail('非官方 catalog 必须拒绝');
        } catch (AiModuleException $error) {
            self::assertInstanceOf(AiModuleException::class, $error);
        }
        try {
            $validator->sanitize([
                'version' => '1.0',
                'updateDataModel' => ['surfaceId' => 'evil', 'path' => '/__proto__/x', 'value' => 1],
            ]);
            self::fail('危险数据路径必须拒绝');
        } catch (AiModuleException $error) {
            self::assertInstanceOf(AiModuleException::class, $error);
        }
        try {
            $validator->sanitize([
                'version' => '1.0',
                'createSurface' => [
                    'surfaceId' => 'evil',
                    'components' => [['id' => 'constructor', 'component' => 'Text', 'text' => 'evil']],
                ],
            ]);
            self::fail('危险组件标识必须拒绝');
        } catch (AiModuleException $error) {
            self::assertInstanceOf(AiModuleException::class, $error);
        }
        $this->expectException(AiModuleException::class);
        $validator->sanitize([
            'version' => '1.0',
            'updateDataModel' => ['surfaceId' => 'evil', 'path' => '/safe', 'value' => ['constructor' => 'evil']],
        ]);
    }
}
