<?php

declare(strict_types=1);

namespace {{NAMESPACE}}\Service;

final class ExampleService
{
    public function __construct(
        private readonly string $pluginCode = '{{PLUGIN_CODE}}',
    ) {
    }

    /** @return array{plugin: string, state: string, table: string} */
    public function summary(): array
    {
        return [
            'plugin' => $this->pluginCode,
            'state' => 'ready',
            'table' => '{{TABLE_NAME}}',
        ];
    }
}
