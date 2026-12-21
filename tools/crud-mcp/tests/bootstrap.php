<?php

declare(strict_types=1);

$vendorAutoload = dirname(__DIR__, 3) . '/server/vendor/autoload.php';
if (!is_file($vendorAutoload)) {
    fwrite(STDERR, "Missing autoload file: {$vendorAutoload}\n");
    exit(1);
}

require_once $vendorAutoload;

$srcRoot = dirname(__DIR__) . '/src';
$testRoot = __DIR__;

spl_autoload_register(static function (string $className) use ($srcRoot, $testRoot): void {
    $testPrefix = 'Sandadmin\\CrudMcp\\Tests\\';
    if (str_starts_with($className, $testPrefix)) {
        $relative = substr($className, strlen($testPrefix));
        $file = $testRoot . '/' . str_replace('\\', '/', $relative) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
        return;
    }

    $srcPrefix = 'Sandadmin\\CrudMcp\\';
    if (str_starts_with($className, $srcPrefix)) {
        $relative = substr($className, strlen($srcPrefix));
        $file = $srcRoot . '/' . str_replace('\\', '/', $relative) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});
