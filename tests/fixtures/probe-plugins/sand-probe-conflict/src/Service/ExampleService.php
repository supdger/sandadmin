<?php

declare(strict_types=1);

namespace plugin\sandprobeconflict\src\Service;

final class ExampleService
{
    public function __construct(
        private readonly string $pluginCode = 'sand-probe',
    ) {
    }

    /** @return array{plugin: string, state: string, table: string} */
    public function summary(): array
    {
        return [
            'plugin' => $this->pluginCode,
            'state' => 'ready',
            'table' => 'sand_probe_record',
        ];
    }
}
