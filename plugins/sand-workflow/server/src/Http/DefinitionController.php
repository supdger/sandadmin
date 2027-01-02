<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Http;

use SandWorkflow\Exception\ValidationException;
use SandWorkflow\Service\WorkflowEngine;

final class DefinitionController
{
    public function __construct(private readonly WorkflowEngine $engine)
    {
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    #[Permission('sand_workflow:definition:create')]
    public function create(array $input): array
    {
        return $this->publishDefinition($input, null);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    #[Permission('sand_workflow:definition:publish')]
    public function publish(array $input): array
    {
        return $this->publishDefinition($input, $this->number($input, 'definition_id'));
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function publishDefinition(array $input, ?int $definitionId): array
    {
        $flow = $input['flow'] ?? null;
        if (!is_array($flow)) {
            throw new ValidationException('流程定义必须是对象');
        }
        $result = $this->engine->publishDefinition(
            $this->number($input, 'org_id'),
            $this->text($input, 'code'),
            $this->text($input, 'name'),
            isset($input['description']) && is_string($input['description']) ? $input['description'] : null,
            $flow,
            $this->number($input, 'actor_id'),
            $this->text($input, 'request_id'),
            $definitionId,
        );

        return [
            'definition_id' => (string) $result['definition_id'],
            'version_id' => (string) $result['version_id'],
            'revision' => $result['revision'],
        ];
    }

    /** @param array<string, mixed> $input */
    private function number(array $input, string $key): int
    {
        $value = $input[$key] ?? 0;
        if (!is_int($value) && !(is_string($value) && preg_match('/^[0-9]+$/', $value) === 1)) {
            throw new ValidationException('缺少正整数参数：' . $key);
        }

        return (int) $value;
    }

    /** @param array<string, mixed> $input */
    private function text(array $input, string $key): string
    {
        $value = $input[$key] ?? '';
        if (!is_string($value) || $value === '') {
            throw new ValidationException('缺少字符串参数：' . $key);
        }

        return $value;
    }
}
