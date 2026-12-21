<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Sandadmin\Infra\Migration\Exception\MigrationConsistencyException;

/**
 * 单命名空间迁移执行计划（P0-01）：
 * 强制把单次执行的全部文件绑定在同一个 MigrationTarget 与同一个命名空间内，
 * 禁止宿主迁移顺便执行插件迁移，也禁止插件迁移顺便执行宿主或其他插件迁移。
 */
final readonly class MigrationPlan
{
    /**
     * @param 'up'|'down' $direction
     * @param list<MigrationFile> $files
     */
    public function __construct(
        public MigrationTarget $target,
        public string $direction,
        public string $entryBoundaryVersion,
        public string $terminalBoundaryVersion,
        public array $files,
        public string $planHash,
    ) {
        foreach ($this->files as $file) {
            if ($file->namespace !== $this->target->namespace) {
                throw new MigrationConsistencyException(
                    "迁移计划禁止跨命名空间执行：目标为 {$this->target->namespace}，出现 {$file->namespace}/{$file->version}"
                );
            }
        }
    }

    public function isEmpty(): bool
    {
        return $this->files === [];
    }

    public function namespace(): string
    {
        return $this->target->namespace;
    }
}
