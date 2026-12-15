<?php

declare(strict_types=1);

$loader = require dirname(__DIR__, 4) . '/server/vendor/autoload.php';
if (!$loader instanceof Composer\Autoload\ClassLoader) {
    throw new RuntimeException('Composer 自动加载器不可用');
}
$loader->addPsr4('SandSpatial\\Floorplan\\', dirname(__DIR__) . '/server/src');
$loader->addPsr4('SandSpatial\\Floorplan\\Tests\\', __DIR__);
