#!/usr/bin/env php
<?php

declare(strict_types=1);

chdir(__DIR__);
require_once __DIR__ . '/vendor/autoload.php';

$commandLine = isset($argv) && is_array($argv) ? $argv : [];
Sandadmin\Application\Audit\AuditStartPreflight::loadEnvironment(__DIR__);
$auditConfig = require __DIR__ . '/config/audit.php';
Sandadmin\Application\Audit\AuditStartPreflight::assertWebCommand($commandLine, $auditConfig);
support\App::run();
