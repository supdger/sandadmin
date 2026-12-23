#!/usr/bin/env php
<?php
chdir(__DIR__);
require_once __DIR__ . '/vendor/autoload.php';
// Workerman 框架日志只保留约 10 MiB，防止进程级异常刷屏写满磁盘。
\Workerman\Worker::$logFileMaxSize = 10 * 1024 * 1024;
support\App::run();
