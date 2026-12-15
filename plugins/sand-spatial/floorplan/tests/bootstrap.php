<?php

declare(strict_types=1);

$loader = require dirname(__DIR__, 4) . '/server/vendor/autoload.php';
$loader->addPsr4('SandSpatial\\Floorplan\\', dirname(__DIR__) . '/server/src');
$loader->addPsr4('SandSpatial\\Floorplan\\Tests\\', __DIR__);
