<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Contract;

/**
 * 候选树中的单文件产物描述。
 */
final readonly class CandidateFile
{
    public function __construct(
        public string $path,
        public string $action,
        public ?string $content,
        public ?string $sha256,
        public int $bytes,
    ) {
    }

    /**
     * @return array{path: string, action: string, sha256: ?string, bytes: int}
     */
    public function toArray(): array
    {
        return [
            'path' => $this->path,
            'action' => $this->action,
            'sha256' => $this->sha256,
            'bytes' => $this->bytes,
        ];
    }
}
