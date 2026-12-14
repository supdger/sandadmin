<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

interface ExportTaskStore
{
    public function add(ExportTask $task): void;

    public function find(string $orgKey, string $id): ?ExportTask;

    /** @return list<ExportTask> */
    public function listFor(string $orgKey, int $limit = 100): array;
}
