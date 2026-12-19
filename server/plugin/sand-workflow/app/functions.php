<?php

declare(strict_types=1);

// 插件目录名带连字符，Webman 的 vendor 自动加载回退无法按目录名推类路径；
// 契约构建生成的是 plugin\sandworkflow 处理器，这里显式登记两条 PSR-4 映射。
spl_autoload_register(static function (string $class): void {
    $prefixes = [
        'SandWorkflow\\' => __DIR__ . '/../server/src/',
        'plugin\\sandworkflow\\' => __DIR__ . '/../',
    ];
    foreach ($prefixes as $prefix => $baseDir) {
        if (!str_starts_with($class, $prefix)) {
            continue;
        }
        $file = $baseDir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
        return;
    }
});
