#!/usr/bin/env php
<?php

declare(strict_types=1);

// 薄 CLI 入口；编排逻辑在 Sandadmin\Infra\Runtime\ReleaseSequence，便于离线单测。

use Sandadmin\Infra\Runtime\ReleaseSequence;

require dirname(__DIR__) . '/vendor/autoload.php';

exit((new ReleaseSequence())->run(array_slice($_SERVER['argv'], 1)));
