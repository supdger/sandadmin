#!/usr/bin/env php
<?php
chdir(__DIR__);
require_once __DIR__ . '/vendor/autoload.php';
// 正式入口必须和安装器使用同一套外置 .env 解析；KernelApp::run 只会补读宿主根 .env。
$setupLayout = \Sandadmin\Module\Setup\SetupLayout::fromServerRoot(run_path());
if (class_exists(\Dotenv\Dotenv::class) && file_exists($setupLayout->envFile)) {
    $envDirectory = dirname($setupLayout->envFile);
    $envName = basename($setupLayout->envFile);
    if (method_exists(\Dotenv\Dotenv::class, 'createUnsafeImmutable')) {
        \Dotenv\Dotenv::createUnsafeImmutable($envDirectory, $envName)->load();
    } else {
        \Dotenv\Dotenv::createMutable($envDirectory, $envName)->load();
    }
}
Sandadmin\Bootstrap\KernelApp::run();
