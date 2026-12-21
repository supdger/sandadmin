<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Contract;

/**
 * 变更计划中的单文件意图。
 */
final readonly class PlannedFile
{
    public const string ACTION_CREATE = 'create';
    public const string ACTION_UPDATE = 'update';
    public const string ACTION_DELETE = 'delete';

    public function __construct(
        public string $path,
        public string $action,
        public bool $generated,
        public string $reason,
    ) {
    }

    /**
     * @return array{path: string, action: string, generated: bool, reason: string}
     */
    public function toArray(): array
    {
        return [
            'path' => $this->path,
            'action' => $this->action,
            'generated' => $this->generated,
            'reason' => $this->reason,
        ];
    }
}
