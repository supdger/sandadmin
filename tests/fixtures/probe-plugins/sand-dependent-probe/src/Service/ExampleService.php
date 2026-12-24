<?php

declare(strict_types=1);

namespace plugin\sanddependentprobe\src\Service;

final class ExampleService
{
    public function __construct(
        private readonly string $pluginCode = 'sand-dependent-probe',
    ) {
    }

    /** @return array{plugin: string, state: string, table: string} */
    public function summary(): array
    {
        return [
            'plugin' => $this->pluginCode,
            'state' => 'ready',
            'table' => 'sand_dependent_probe_record',
        ];
    }
}
