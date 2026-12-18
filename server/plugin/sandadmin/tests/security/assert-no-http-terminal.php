<?php
// 安全 P0-F5（宿主前端）：管理端不得再请求 HTTP 在线终端或提供终端入口。
// 用法：php server/plugin/sandadmin/tests/security/assert-no-http-terminal.php（仓库根目录）
declare(strict_types=1);

$root = dirname(__DIR__, 5) . '/admin-web/src';
$fail = [];
if (!is_dir($root)) {
    fwrite(STDERR, "FAIL 前端源码目录不存在：{$root}
");
    exit(1);
}
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    if (!$file instanceof SplFileInfo || !preg_match('/\.(ts|tsx|js|jsx)$/', $file->getFilename())) {
        continue;
    }
    $src = (string) file_get_contents($file->getPathname());
    $rel = substr($file->getPathname(), strlen($root) + 1);
    // 去掉注释后再查，避免说明文字误报
    $code = preg_replace('#/\*.*?\*/|(?<!:)//[^\n]*#s', '', $src) ?? $src;
    if (preg_match("#['\"`][^'\"`]*/index/terminal#", $code)) {
        $fail[] = "$rel: 引用 /index/terminal";
    }
    if (preg_match('/text\/event-stream/', $code) && str_contains($rel, 'terminal')) {
        $fail[] = "$rel: 终端 SSE 请求";
    }
    if (str_contains($code, '依赖安装终端')) {
        $fail[] = "$rel: 终端入口按钮";
    }
}
if ($fail) {
    fwrite(STDERR, "FAIL
  " . implode("
  ", $fail) . "
");
    exit(1);
}
echo "PASS 前端无 HTTP 终端请求与入口
";
