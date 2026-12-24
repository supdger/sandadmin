#!/usr/bin/env php
<?php

declare(strict_types=1);

chdir(__DIR__);
require_once __DIR__ . '/vendor/autoload.php';
\Sandadmin\Bootstrap\SetupStartNotice::emitIfFresh(__DIR__, $argv);
support\App::run();
