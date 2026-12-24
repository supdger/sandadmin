<?php

declare(strict_types=1);

namespace plugin\sandpgprobe\src\Service;

final class ExampleService
{
    public function __construct(
        private readonly string $pluginCode = 'sand-pgprobe',
    ) {
    }

    /** @return array{plugin: string, state: string, table: string} */
    public function summary(): array
    {
        return [
            'plugin' => $this->pluginCode,
            'state' => 'ready',
            'table' => 'sand_pgprobe_record',
        ];
    }
}
