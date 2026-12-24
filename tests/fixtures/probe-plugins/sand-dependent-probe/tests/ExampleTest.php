<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Service/ExampleService.php';

use plugin\sanddependentprobe\src\Service\ExampleService;

$summary = (new ExampleService())->summary();
if (($summary['plugin'] ?? null) !== 'sand-dependent-probe') {
    fwrite(STDERR, "FAIL 插件标识不符合预期\n");
    exit(1);
}
if (($summary['table'] ?? null) !== 'sand_dependent_probe_record') {
    fwrite(STDERR, "FAIL 示例表名不符合预期\n");
    exit(1);
}
$manifestRaw = file_get_contents(dirname(__DIR__) . '/manifest.json');
$manifest = is_string($manifestRaw) ? json_decode($manifestRaw, true) : null;
if (!is_array($manifest) || ($manifest['uninstall']['data_policy'] ?? null) !== 'retain') {
    fwrite(STDERR, "FAIL 卸载数据保留声明缺失\n");
    exit(1);
}

echo "PASS ExampleTest\n";
