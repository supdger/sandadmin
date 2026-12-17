<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Http;

use SandWorkflow\Exception\ValidationException;
use SandWorkflow\Service\WorkflowEngine;

final class TaskController
{
    public function __construct(private readonly WorkflowEngine $engine)
    {
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    #[Permission('sand_workflow:task:read')]
    public function index(array $input): array
    {
        $items = [];
        foreach ($this->engine->pendingTasks($this->number($input, 'org_id'), $this->number($input, 'assignee_id')) as $row) {
            foreach (['id', 'org_id', 'instance_id', 'token_id', 'assignee_id'] as $key) {
                if (isset($row[$key])) {
                    $row[$key] = (string) $row[$key];
                }
            }
            $items[] = $row;
        }

        return ['items' => $items];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    #[Permission('sand_workflow:task:approve')]
    public function approve(array $input): array
    {
        $this->engine->approve(
            $this->number($input, 'org_id'),
            $this->number($input, 'task_id'),
            $this->number($input, 'actor_id'),
            $this->comment($input),
            $this->text($input, 'request_id'),
        );

        return ['state' => 'approved'];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    #[Permission('sand_workflow:task:return')]
    public function returnBack(array $input): array
    {
        $this->engine->returnBack(
            $this->number($input, 'org_id'),
            $this->number($input, 'task_id'),
            $this->number($input, 'actor_id'),
            $this->text($input, 'target_node'),
            $this->comment($input),
            $this->text($input, 'request_id'),
        );

        return ['state' => 'returned'];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    #[Permission('sand_workflow:task:transfer')]
    public function transfer(array $input): array
    {
        $this->engine->transfer(
            $this->number($input, 'org_id'),
            $this->number($input, 'task_id'),
            $this->number($input, 'actor_id'),
            $this->number($input, 'target_user_id'),
            $this->comment($input),
            $this->text($input, 'request_id'),
        );

        return ['state' => 'transferred'];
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
