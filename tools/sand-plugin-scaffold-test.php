#!/usr/bin/env php
<?php

declare(strict_types=1);

// 脚手架端到端自测：生成、逐文件 php -l、合规体检、负例检查，最后清理 /tmp。

function removeTree(string $path): void
{
    if (!file_exists($path)) {
        return;
    }
    if (!is_dir($path)) {
        unlink($path);
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $item) {
        if (!$item instanceof SplFileInfo) {
            continue;
        }
        if ($item->isDir()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($path);
}

/** @return list<string> */
function phpFiles(string $root): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    );
    foreach ($iterator as $item) {
        if ($item instanceof SplFileInfo && $item->isFile() && $item->getExtension() === 'php') {
            $files[] = $item->getPathname();
        }
    }
    sort($files);

    return $files;
}

/** @param list<string> $lines */
function runCommand(string $command, array &$lines): int
{
    $status = 0;
    exec($command . ' 2>&1', $lines, $status);

    return $status;
}

function mustPass(string $command, string $label): void
{
    $lines = [];
    $status = runCommand($command, $lines);
    if ($status !== 0) {
        throw new RuntimeException($label . " 失败\n" . implode("\n", $lines));
    }
}

$root = sys_get_temp_dir() . '/sand-plugin-scaffold-' . getmypid() . '-' . bin2hex(random_bytes(4));
$pluginDir = $root . '/sand-demo';
$init = dirname(__FILE__) . '/sand-plugin-init.php';
$check = dirname(__FILE__) . '/sand-plugin-check.php';

try {
    if (!mkdir($root, 0755, true) && !is_dir($root)) {
        throw new RuntimeException('无法创建临时目录：' . $root);
    }

    $php = escapeshellarg(PHP_BINARY);
    mustPass(
        $php . ' ' . escapeshellarg($init) . ' sand-demo --with-ai --dir=' . escapeshellarg($pluginDir),
        '插件骨架生成',
    );
    foreach (['manifest.json', 'src/AiExtension.php', 'config/ai.php', 'config/route.php', 'database/migrations/0001_create_record.sql', 'tests/ExampleTest.php'] as $relative) {
        if (!is_file($pluginDir . '/' . $relative)) {
            throw new RuntimeException('生成结果缺少：' . $relative);
        }
    }
    $controller = file_get_contents($pluginDir . '/src/Controller/ExampleController.php');
    if (!is_string($controller) || !str_contains($controller, "'code' => 'OK'") || !str_contains($controller, "'request_id' => \$requestId")) {
        throw new RuntimeException('示例接口成功信封不符合 1.x 契约');
    }
    if (!str_contains($controller, "->can('sand_demo:record:read')")) {
        throw new RuntimeException('示例接口缺少声明权限的实际判定');
    }

    foreach (phpFiles($pluginDir) as $file) {
        mustPass($php . ' -l ' . escapeshellarg($file), 'php -l ' . basename($file));
    }
    mustPass($php . ' ' . escapeshellarg($check) . ' ' . escapeshellarg($pluginDir), '插件合规体检');
    mustPass($php . ' ' . escapeshellarg($pluginDir . '/tests/ExampleTest.php'), '生成插件自测');

    $hostAutoload = dirname(__DIR__) . '/server/vendor/autoload.php';
    if (!is_file($hostAutoload)) {
        throw new RuntimeException('缺少宿主依赖，无法校验 SandAI 扩展骨架：server/vendor/autoload.php');
    }
    require_once $hostAutoload;
    require_once $pluginDir . '/src/autoload.php';
    $aiConfig = require $pluginDir . '/config/ai.php';
    if (!is_array($aiConfig)) {
        throw new RuntimeException('生成的 SandAI 配置必须返回数组');
    }
    $catalog = Sandadmin\Module\Ai\AiExtensionCatalog::fromPluginConfig(['sand-demo' => ['ai' => $aiConfig]]);
    $extension = $catalog->extensions[0] ?? null;
    if (!$extension instanceof Sandadmin\Domain\Ai\AiExtension) {
        throw new RuntimeException('生成的 SandAI 配置未能装载扩展实例');
    }
    $tools = new Sandadmin\Domain\Ai\AiToolRegistry();
    $agents = new Sandadmin\Domain\Ai\AiAgentRegistry($tools);
    $knowledge = new Sandadmin\Domain\Ai\AiKnowledgeRegistry();
    $registrar = new Sandadmin\Domain\Ai\AiExtensionRegistrar($extension->pluginCode());
    $extension->register($registrar);
    $registrar->commit($tools, $agents, $knowledge);
    if ($tools->get('sand_demo_record_search')?->permission !== 'sand_demo:record:read'
        || $agents->get('sand_demo.assistant')?->permission !== 'sand_demo:record:read') {
        throw new RuntimeException('生成的 SandAI 工具与 Agent 权限码未对齐插件权限域');
    }

    $longPluginDir = $root . '/sand-document-management-workflow';
    $lines = [];
    $status = runCommand(
        $php . ' ' . escapeshellarg($init) . ' sand-document-management-workflow --with-ai --dir=' . escapeshellarg($longPluginDir),
        $lines,
    );
    if ($status === 0 || file_exists($longPluginDir)) {
        throw new RuntimeException('超长 SandAI 插件词干未被生成器拦截');
    }

    $manifestFile = $pluginDir . '/manifest.json';
    $manifestRaw = file_get_contents($manifestFile);
    $manifest = is_string($manifestRaw) ? json_decode($manifestRaw, true) : null;
    if (!is_array($manifest)) {
        throw new RuntimeException('生成的 manifest.json 无法解析');
    }
    $manifest['requires'] = ['sand-other' => '1.0'];
    file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    $lines = [];
    $status = runCommand($php . ' ' . escapeshellarg($check) . ' ' . escapeshellarg($pluginDir), $lines);
    if ($status === 0) {
        throw new RuntimeException('非法依赖区间未被体检拦截');
    }
    file_put_contents($manifestFile, $manifestRaw);
    $manifest = json_decode((string) $manifestRaw, true);
    $manifest['migrations']['directories']['pgsql'] = '';
    file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    $lines = [];
    $status = runCommand($php . ' ' . escapeshellarg($check) . ' ' . escapeshellarg($pluginDir), $lines);
    if ($status === 0) {
        throw new RuntimeException('空迁移目录未被体检拦截');
    }

    $migrationRoot = $pluginDir . '/database/migrations';
    foreach (['pgsql', 'mysql'] as $database) {
        if (!mkdir($migrationRoot . '/' . $database, 0755, true) && !is_dir($migrationRoot . '/' . $database)) {
            throw new RuntimeException('无法创建分库迁移测试目录');
        }
        foreach (['0001_create_record.sql', '0001_create_record.down.sql'] as $migrationFile) {
            copy($migrationRoot . '/' . $migrationFile, $migrationRoot . '/' . $database . '/' . $migrationFile);
        }
    }
    unlink($migrationRoot . '/0001_create_record.sql');
    unlink($migrationRoot . '/0001_create_record.down.sql');
    $manifest = json_decode((string) $manifestRaw, true);
    $manifest['migrations']['directories'] = [
        'pgsql' => 'database/migrations/pgsql',
        'mysql' => 'database/migrations/mysql',
    ];
    file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    mustPass($php . ' ' . escapeshellarg($check) . ' ' . escapeshellarg($pluginDir), '分库迁移合规体检');
    unlink($migrationRoot . '/mysql/0001_create_record.down.sql');
    $lines = [];
    $status = runCommand($php . ' ' . escapeshellarg($check) . ' ' . escapeshellarg($pluginDir), $lines);
    if ($status === 0) {
        throw new RuntimeException('分库迁移缺少回退文件未被体检拦截');
    }

    $rogue = $pluginDir . '/vendor/rogue/package';
    if (!mkdir($rogue, 0755, true) && !is_dir($rogue)) {
        throw new RuntimeException('无法制造 vendor 负例');
    }
    file_put_contents($rogue . '/Rogue.php', "<?php\n");
    $lines = [];
    $status = runCommand($php . ' ' . escapeshellarg($check) . ' ' . escapeshellarg($pluginDir), $lines);
    if ($status === 0) {
        throw new RuntimeException('vendor 负例未被体检拦截');
    }

    echo "PASS 插件脚手架端到端自测通过，临时目录已清理\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'FAIL ' . $error->getMessage() . "\n");
    removeTree($root);
    exit(1);
}

removeTree($root);
