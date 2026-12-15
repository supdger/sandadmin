<?php

declare(strict_types=1);

$hostVendor = dirname(__DIR__, 3) . '/server/vendor/autoload.php';
if (is_file($hostVendor)) {
    require_once $hostVendor;
}

require_once __DIR__ . '/TestSchema.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'plugin\\sandoa\\app\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = dirname(__DIR__) . '/app/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
