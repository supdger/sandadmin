#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

require dirname(__DIR__) . '/vendor/autoload.php';

exit(\Sandadmin\Infra\Setup\UpgradeCommand::main($argv, dirname(__DIR__)));
