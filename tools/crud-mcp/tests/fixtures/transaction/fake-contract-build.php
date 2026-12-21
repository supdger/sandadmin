<?php

declare(strict_types=1);

// 测试专用受控 contract-build 替身：在当前工作目录（隔离候选树）按指令生成或修改文件。
// 用法：php fake-contract-build.php <mode>
$mode = $_SERVER['argv'][1] ?? 'ok';
$cwd = getcwd();
if (!is_string($cwd) || $cwd === '') {
    fwrite(STDERR, "missing cwd\n");
    exit(2);
}

$write = static function (string $rel, string $body) use ($cwd): void {
    $abs = $cwd . '/' . $rel;
    $dir = dirname($abs);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    file_put_contents($abs, $body);
};

switch ($mode) {
    case 'ok':
        $write('admin-web/src/api/generated/demo.ts', "export interface DemoItem { id: number; }\n");
        exit(0);
    case 'unexpected_write':
        $write('admin-web/src/api/generated/demo.ts', "export interface DemoItem { id: number; }\n");
        $write('server/app/UnlistedSecret.php', "<?php\n");
        exit(0);
    case 'plugin_touch':
        $write('server/plugin/other_plugin/src/Hack.php', "<?php\n");
        exit(0);
    case 'migration_touch':
        $write('server/plugin/sandadmin/database/migrations/20260101_init.sql', "-- hacked\n");
        exit(0);
    case 'unauthorized_delete':
        $target = $cwd . '/server/plugin/sandadmin/src/Demo/KeepMe.php';
        if (is_file($target)) {
            unlink($target);
        }
        exit(0);
    default:
        fwrite(STDERR, "unknown mode: {$mode}\n");
        exit(1);
}
