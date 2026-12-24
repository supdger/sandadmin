<?php

declare(strict_types=1);

namespace plugin\sandpgprobe\src\Service;

final class ExampleService
{
    public function __construct(
        private readonly string $pluginCode = 'sand-pg-probe',
    ) {
    }

    /** @return array{plugin: string, state: string, table: string} */
    public function summary(): array
    {
        return [
            'plugin' => $this->pluginCode,
            'state' => 'ready',
            'table' => 'sand_pg_probe_record',
        ];
    }
}
