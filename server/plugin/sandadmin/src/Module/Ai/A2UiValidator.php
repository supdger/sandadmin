<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Sandadmin\Application\Error\ErrorText;

/** A2UI v1.0 出站卡片守门：只放行安全白名单组件，未知字段拒绝，字符串字段净化。 */
final readonly class A2UiValidator
{
    private const COMPONENTS = [
        'Card' => ['id', 'component', 'child', 'weight'],
        'Column' => ['id', 'component', 'children', 'justify', 'align', 'weight'],
        'Row' => ['id', 'component', 'children', 'justify', 'align', 'weight'],
        'List' => ['id', 'component', 'children', 'direction', 'align', 'weight'],
        'Text' => ['id', 'component', 'text', 'variant', 'weight'],
        'Divider' => ['id', 'component', 'axis', 'weight'],
        'Button' => ['id', 'component', 'child', 'variant', 'action', 'weight'],
    ];
    private const MESSAGE_TYPES = ['createSurface', 'updateComponents', 'updateDataModel', 'deleteSurface'];
    private const MAX_DEPTH = 8;
    private const MAX_COMPONENTS = 80;

    /**
     * @param array<string, mixed> $message
     *
     * @return array<string, mixed>
     */
    public function sanitize(array $message): array
    {
        if (($message['version'] ?? null) !== '1.0') {
            throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
        }
        $types = [];
        foreach (array_keys($message) as $key) {
            if ($key !== 'version') {
                $types[] = $key;
            }
        }
        if (count($types) !== 1 || !in_array($types[0], self::MESSAGE_TYPES, true)) {
            throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
        }
        $type = $types[0];
        $payload = $message[$type] ?? null;
        if (!is_array($payload)) {
            throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
        }
        $payload = $this->stringKeyed($payload);
        $cleanPayload = match ($type) {
            'createSurface' => $this->createSurface($payload),
            'updateComponents' => $this->updateComponents($payload),
            'updateDataModel' => $this->updateDataModel($payload),
            default => $this->deleteSurface($payload),
        };

        return ['version' => '1.0', $type => $cleanPayload];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function createSurface(array $payload): array
    {
        $this->onlyKeys($payload, ['surfaceId', 'catalogId', 'sendDataModel', 'components', 'dataModel']);
        $clean = ['surfaceId' => $this->identifier($payload['surfaceId'] ?? null)];
        if (array_key_exists('catalogId', $payload)) {
            $catalog = $payload['catalogId'];
            if ($catalog !== 'https://a2ui.org/specification/v1_0/catalogs/basic/catalog.json') {
                throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
            }
            $clean['catalogId'] = $catalog;
        }
        if (array_key_exists('sendDataModel', $payload)) {
            if (!is_bool($payload['sendDataModel'])) {
                throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
            }
            $clean['sendDataModel'] = $payload['sendDataModel'];
        }
        if (array_key_exists('components', $payload)) {
            $clean['components'] = $this->components($payload['components'], true);
        }
        if (array_key_exists('dataModel', $payload)) {
            if (!is_array($payload['dataModel'])) {
                throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
            }
            $clean['dataModel'] = $this->scalarTree($payload['dataModel'], 1);
        }

        return $clean;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function updateComponents(array $payload): array
    {
        $this->onlyKeys($payload, ['surfaceId', 'components']);

        return [
            'surfaceId' => $this->identifier($payload['surfaceId'] ?? null),
            'components' => $this->components($payload['components'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function updateDataModel(array $payload): array
    {
        $this->onlyKeys($payload, ['surfaceId', 'path', 'value']);
        $clean = ['surfaceId' => $this->identifier($payload['surfaceId'] ?? null)];
        if (array_key_exists('path', $payload)) {
            $path = $payload['path'];
            $clean['path'] = $this->dataPath($path);
        }
        if (!array_key_exists('value', $payload)) {
            throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
        }
        $clean['value'] = $this->scalarTree($payload['value'], 1);

        return $clean;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function deleteSurface(array $payload): array
    {
        $this->onlyKeys($payload, ['surfaceId']);

        return ['surfaceId' => $this->identifier($payload['surfaceId'] ?? null)];
    }

    /** @return list<array<string, mixed>> */
    private function components(mixed $components, bool $requireInternalReferences = false): array
    {
        if (!is_array($components) || !array_is_list($components) || $components === [] || count($components) > self::MAX_COMPONENTS) {
            throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
        }
        $clean = [];
        $ids = [];
        foreach ($components as $component) {
            if (!is_array($component)) {
                throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
            }
            $inputComponent = $this->stringKeyed($component);
            $id = $this->identifier($inputComponent['id'] ?? null);
            $cleanComponent = $this->component($inputComponent);
            if (isset($ids[$id])) {
                throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
            }
            $ids[$id] = true;
            $clean[] = $cleanComponent;
        }
        $referencesById = [];
        foreach ($clean as $component) {
            $id = is_string($component['id'] ?? null) ? $component['id'] : '';
            $referencesById[$id] = $this->references($component);
        }
        $this->assertComponentGraph($referencesById);
        if ($requireInternalReferences) {
            foreach ($clean as $component) {
                foreach ($this->references($component) as $reference) {
                    if (!isset($ids[$reference])) {
                        throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
                    }
                }
            }
        }

        return $clean;
    }

    /**
     * @param array<string, mixed> $component
     *
     * @return array<string, mixed>
     */
    private function component(array $component): array
    {
        $kind = $component['component'] ?? null;
        if (!is_string($kind) || !array_key_exists($kind, self::COMPONENTS)) {
            throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
        }
        $this->onlyKeys($component, self::COMPONENTS[$kind]);
        $clean = [
            'id' => $this->identifier($component['id'] ?? null),
            'component' => $kind,
        ];
        if (array_key_exists('weight', $component)) {
            $weight = $component['weight'];
            if ((!is_int($weight) && !is_float($weight)) || !is_finite((float) $weight)) {
                throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
            }
            $clean['weight'] = $weight;
        }
        $enums = [
            'variant' => match ($kind) {
                'Text' => ['caption', 'body'],
                'Button' => ['default', 'primary', 'borderless'],
                default => [],
            },
            'justify' => ['start', 'center', 'end', 'spaceBetween', 'spaceAround', 'spaceEvenly', 'stretch'],
            'align' => ['start', 'center', 'end', 'stretch'],
            'direction' => ['vertical', 'horizontal'],
            'axis' => ['horizontal', 'vertical'],
        ];
        foreach ($enums as $key => $allowed) {
            if (!array_key_exists($key, $component)) {
                continue;
            }
            $value = $component[$key];
            if (!is_string($value) || !in_array($value, $allowed, true)) {
                throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
            }
            $clean[$key] = $value;
        }
        if (array_key_exists('text', $component)) {
            $text = $component['text'];
            if (!is_string($text) || mb_strlen($text) > 4000) {
                throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
            }
            $clean['text'] = $this->text($text);
        }
        if (array_key_exists('child', $component)) {
            $clean['child'] = $this->identifier($component['child'] ?? null);
        }
        if (array_key_exists('children', $component)) {
            $children = $component['children'];
            if (!is_array($children)) {
                throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
            }
            if (array_is_list($children)) {
                if (count($children) > 30) {
                    throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
                }
                $cleanChildren = [];
                foreach ($children as $child) {
                    $cleanChildren[] = $this->identifier($child);
                }
                $clean['children'] = $cleanChildren;
            } else {
                $template = $this->stringKeyed($children);
                $this->onlyKeys($template, ['componentId', 'path']);
                if (!array_key_exists('componentId', $template) || !array_key_exists('path', $template)) {
                    throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
                }
                $clean['children'] = [
                    'componentId' => $this->identifier($template['componentId']),
                    'path' => $this->dataPath($template['path']),
                ];
            }
        }
        if (array_key_exists('action', $component)) {
            $clean['action'] = $this->action($component['action']);
        }
        $required = match ($kind) {
            'Card' => ['child'],
            'Column', 'Row', 'List' => ['children'],
            'Text' => ['text'],
            'Button' => ['child', 'action'],
            default => [],
        };
        foreach ($required as $key) {
            if (!array_key_exists($key, $component)) {
                throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
            }
        }

        return $clean;
    }

    /** @return array<string, mixed> */
    private function action(mixed $action): array
    {
        if (!is_array($action)) {
            throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
        }
        $action = $this->stringKeyed($action);
        $keys = array_keys($action);
        if ($keys !== ['event']) {
            throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
        }
        $event = $action['event'];
        if (!is_array($event)) {
            throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
        }
        $event = $this->stringKeyed($event);
        $this->onlyKeys($event, ['name', 'userMessage', 'context']);
        $cleanEvent = ['name' => $this->identifier($event['name'] ?? null)];
        if (array_key_exists('userMessage', $event)) {
            $message = $event['userMessage'];
            if (!is_string($message) || mb_strlen($message) > 1000) {
                throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
            }
            $cleanEvent['userMessage'] = $this->text($message);
        }
        if (array_key_exists('context', $event)) {
            if (!is_array($event['context'])) {
                throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
            }
            $cleanEvent['context'] = $this->scalarTree($event['context'], 1);
        }

        return ['event' => $cleanEvent];
    }

    /**
     * @param array<string, mixed> $value
     * @param list<string> $allowed
     */
    private function onlyKeys(array $value, array $allowed): void
    {
        foreach (array_keys($value) as $key) {
            if (!in_array($key, $allowed, true)) {
                throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return array<string, mixed>
     */
    private function stringKeyed(array $value): array
    {
        $clean = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
            }
            $clean[$key] = $item;
        }

        return $clean;
    }


    /**
     * @param array<string, mixed> $component
     *
     * @return list<string>
     */
    private function references(array $component): array
    {
        $references = [];
        $child = $component['child'] ?? null;
        if (is_string($child)) {
            $references[] = $child;
        }
        $children = $component['children'] ?? null;
        if (is_array($children) && array_is_list($children)) {
            foreach ($children as $item) {
                if (is_string($item)) {
                    $references[] = $item;
                }
            }
        } elseif (is_array($children)) {
            $templateId = $children['componentId'] ?? null;
            if (is_string($templateId)) {
                $references[] = $templateId;
            }
        }

        return $references;
    }

    /** @param array<string, list<string>> $referencesById */
    private function assertComponentGraph(array $referencesById): void
    {
        $states = [];
        foreach (array_keys($referencesById) as $id) {
            $this->walkComponentGraph($id, $referencesById, $states, 1);
        }
    }

    /**
     * @param array<string, list<string>> $referencesById
     * @param array<string, string> $states
     */
    private function walkComponentGraph(string $id, array $referencesById, array &$states, int $depth): void
    {
        if ($depth > self::MAX_DEPTH || ($states[$id] ?? null) === 'visiting') {
            throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
        }
        if (($states[$id] ?? null) === 'done') {
            return;
        }
        $states[$id] = 'visiting';
        foreach ($referencesById[$id] ?? [] as $reference) {
            if (array_key_exists($reference, $referencesById)) {
                $this->walkComponentGraph($reference, $referencesById, $states, $depth + 1);
            }
        }
        $states[$id] = 'done';
    }

    private function dataPath(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^\/[a-zA-Z0-9_\/-]{0,200}$/', $value) !== 1 || str_contains($value, '//')) {
            throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
        }
        foreach (explode('/', trim($value, '/')) as $segment) {
            if (in_array($segment, ['__proto__', 'prototype', 'constructor'], true)) {
                throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
            }
        }

        return $value;
    }

    private function identifier(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^[a-zA-Z_][a-zA-Z0-9_.:-]{0,63}$/', $value) !== 1 || in_array($value, ['__proto__', 'prototype', 'constructor'], true)) {
            throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
        }

        return $value;
    }

    private function text(string $value): string
    {
        $value = strip_tags($value);
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
        if (preg_match('/(?:javascript|vbscript|data)\s*:/i', $value) === 1) {
            throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
        }

        return $value;
    }

    /** @return null|string|int|float|bool|array<array-key, mixed> */
    private function scalarTree(mixed $value, int $depth): null|string|int|float|bool|array
    {
        if ($depth > self::MAX_DEPTH) {
            throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
        }
        if ($value === null || is_bool($value) || is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
            }
            return $value;
        }
        if (is_string($value)) {
            if (mb_strlen($value) > 4000) {
                throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
            }
            return $this->text($value);
        }
        if (is_array($value)) {
            $clean = [];
            foreach ($value as $key => $item) {
                if (is_string($key) && in_array($key, ['__proto__', 'prototype', 'constructor'], true)) {
                    throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
                }
                $clean[$key] = $this->scalarTree($item, $depth + 1);
            }
            return $clean;
        }
        throw AiModuleException::invalid(['a2ui' => [ErrorText::detail('ai_a2ui_invalid')]]);
    }
}
