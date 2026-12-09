<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Http;

use SandWorkflow\Exception\ValidationException;
use SandWorkflow\Service\WorkflowEngine;

final class InstanceController
{
    public function __construct(private readonly WorkflowEngine $engine)
    {
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    #[Permission('sand_workflow:instance:read')]
    public function index(array $input): array
    {
        $items = [];
        foreach ($this->engine->listInstances($this->number($input, 'org_id')) as $row) {
            $items[] = $this->present($row);
        }

        return ['items' => $items];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    #[Permission('sand_workflow:instance:start')]
    public function start(array $input): array
    {
        $variables = $input['variables'] ?? [];
        if (!is_array($variables)) {
            throw new ValidationException('表单变量必须是对象');
        }
        $row = $this->engine->startInstance(
            $this->number($input, 'org_id'),
            $this->number($input, 'definition_id'),
            isset($input['version_id']) ? $this->number($input, 'version_id') : null,
            $variables,
            $this->text($input, 'title'),
            isset($input['business_type']) && is_string($input['business_type']) ? $input['business_type'] : '',
            isset($input['business_id']) && is_string($input['business_id']) ? $input['business_id'] : '',
            $this->number($input, 'actor_id'),
            $this->text($input, 'request_id'),
        );

        return $this->present($row);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    #[Permission('sand_workflow:instance:withdraw')]
    public function withdraw(array $input): array
    {
        $this->engine->withdraw(
            $this->number($input, 'org_id'),
            $this->number($input, 'instance_id'),
            $this->number($input, 'actor_id'),
            $this->comment($input),
            $this->text($input, 'request_id'),
        );

        return ['state' => 'withdrawn'];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    #[Permission('sand_workflow:instance:terminate')]
    public function terminate(array $input): array
    {
        $this->engine->terminate(
            $this->number($input, 'org_id'),
            $this->number($input, 'instance_id'),
            $this->number($input, 'actor_id'),
            $this->comment($input),
            $this->text($input, 'request_id'),
        );

        return ['state' => 'terminated'];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function present(array $row): array
    {
        foreach (['id', 'org_id', 'definition_id', 'version_id', 'started_by'] as $key) {
            if (isset($row[$key])) {
                $row[$key] = (string) $row[$key];
            }
        }

        return $row;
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

    /** @param array<string, mixed> $input */
    private function comment(array $input): string
    {
        return isset($input['comment']) && is_string($input['comment']) ? $input['comment'] : '';
    }
}
