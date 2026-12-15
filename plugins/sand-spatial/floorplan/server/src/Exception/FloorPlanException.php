<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandSpatial\Floorplan\Exception;

class FloorPlanException extends \RuntimeException
{
    public readonly string $errorCode;
    public readonly int $status;

    /** @var array<string, list<string>> */
    public readonly array $fields;

    /** @param array<string, string|list<string>> $fields */
    public function __construct(string $errorCode, string $message, int $status, array $fields = [])
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
        $this->status = $status;
        $normalized = [];
        foreach ($fields as $field => $messages) {
            $normalized[$field] = is_string($messages) ? [$messages] : $messages;
        }
        $this->fields = $normalized;
    }
}
