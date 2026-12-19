<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Service/ExampleService.php';

use {{NAMESPACE}}\Service\ExampleService;

$summary = (new ExampleService())->summary();
if (($summary['plugin'] ?? null) !== '{{PLUGIN_CODE}}') {
    fwrite(STDERR, "FAIL 插件标识不符合预期\n");
    exit(1);
}
if (($summary['table'] ?? null) !== '{{TABLE_NAME}}') {
    fwrite(STDERR, "FAIL 示例表名不符合预期\n");
    exit(1);
}

echo "PASS ExampleTest\n";
