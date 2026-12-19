<?php

declare(strict_types=1);

$loader = require dirname(__DIR__, 3) . '/vendor/autoload.php';
$loader->addPsr4('SandWorkflow\\', dirname(__DIR__) . '/server/src');
$loader->addPsr4('plugin\\sandworkflow\\', dirname(__DIR__));
$loader->addPsr4('SandWorkflow\\Tests\\', __DIR__);
