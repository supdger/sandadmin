#!/usr/bin/env php
<?php

declare(strict_types=1);

// S08 脚手架、发行 ZIP、合规校验器与探针插件端到端自测；结束后清理全部临时物。

function sstRemoveTree(string $path): void
{
    if (!file_exists($path)) {
        return;
    }
    if (!is_dir($path) || is_link($path)) {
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
        if ($item->isDir() && !$item->isLink()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($path);
}

/** @param list<string> $lines */
function sstRun(string $command, array &$lines): int
{
    $status = 0;
    exec($command . ' 2>&1', $lines, $status);

    return $status;
}

function sstPass(string $label, int &$pass): void
{
    $pass++;
    echo "PASS {$label}\n";
}

function sstFail(string $label, string $detail, int &$fail): void
{
    $fail++;
    fwrite(STDERR, "FAIL {$label}：{$detail}\n");
}

function sstAssert(bool $condition, string $label, string $detail, int &$pass, int &$fail): void
{
    if ($condition) {
        sstPass($label, $pass);
    } else {
        sstFail($label, $detail, $fail);
    }
}

function sstMustRun(string $command, string $label, int &$pass, int &$fail): bool
{
    $lines = [];
    $status = sstRun($command, $lines);
    if ($status === 0) {
        sstPass($label, $pass);
        return true;
    }
    sstFail($label, implode("\n", $lines), $fail);

    return false;
}

/** @return array<string,mixed>|null */
function sstJsonFile(string $file): ?array
{
    $raw = is_file($file) ? file_get_contents($file) : false;
    $decoded = is_string($raw) ? json_decode($raw, true) : null;

    return is_array($decoded) ? $decoded : null;
}

/** @return array<string,mixed>|null */
function sstJsonOutput(array $lines): ?array
{
    $decoded = json_decode(implode("\n", $lines), true);

    return is_array($decoded) ? $decoded : null;
}

/** @param list<string> $files */
function sstZipNames(string $zipPath): array
{
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
        return [];
    }
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if (is_string($name)) {
            $names[] = $name;
        }
    }
    $zip->close();

    return $names;
}

$repoRoot = dirname(__DIR__);
$init = $repoRoot . '/tools/sand-plugin-init.php';
$check = $repoRoot . '/tools/sand-plugin-check.php';
$probeRoot = $repoRoot . '/tests/fixtures/probe-plugins';
$workDir = sys_get_temp_dir() . '/sand-plugin-scaffold-' . getmypid() . '-' . bin2hex(random_bytes(4));
$pass = 0;
$fail = 0;
$php = escapeshellarg(PHP_BINARY);

try {
    if (!mkdir($workDir, 0755, true) && !is_dir($workDir)) {
        throw new RuntimeException('无法创建临时目录');
    }

    $demoDir = $workDir . '/generated/sand-demo';
    $demoZip = $workDir . '/sand-demo-0.1.0.zip';
    sstMustRun(
        $php . ' ' . escapeshellarg($init)
        . ' --app=sand-demo --name=' . escapeshellarg('演示插件')
        . ' --db=dual --with-frontend --with-ai --out=' . escapeshellarg($workDir . '/generated')
        . ' --zip=' . escapeshellarg($demoZip),
        '生成双库 + 前端 + 可选 AI 插件骨架',
        $pass,
        $fail,
    );
    foreach ([
        'manifest.json', 'src/AiExtension.php', 'app/PermissionCatalog.php', 'plugin-web/sand-demo/index.tsx', 'plugin-web/sand-demo/routes.ts',
        'database/migrations/pgsql/0001_create_record.sql', 'database/migrations/pgsql/schema-contract.json',
        'database/migrations/mysql/0001_create_record.sql', 'database/migrations/mysql/schema-contract.json',
        'composer.lock', 'sbom.cdx.json', 'tests/ExampleTest.php',
    ] as $relative) {
        sstAssert(is_file($demoDir . '/' . $relative), '生成文件存在 ' . $relative, $demoDir . '/' . $relative . ' 不存在', $pass, $fail);
    }
    $manifest = sstJsonFile($demoDir . '/manifest.json');
    sstAssert(
        is_array($manifest)
        && ($manifest['databases'] ?? null) === ['pgsql', 'mysql']
        && ($manifest['supported_databases'] ?? null) === ['pgsql', 'mysql']
        && ($manifest['uninstall']['data_policy'] ?? null) === 'retain'
        && !isset($manifest['kernel_api_max'])
        && isset($manifest['migrations'])
        && ($manifest['migrations']['namespace'] ?? null) === 'sand-demo'
        && ($manifest['migrations']['directories'] ?? null) === ['pgsql' => 'database/migrations/pgsql', 'mysql' => 'database/migrations/mysql']
        && !isset($manifest['x_n00_migration_fixture'])
        && ($manifest['ai']['optional'] ?? null) === true
        && !isset($manifest['requires']['sand-ai']),
        '双库、保留数据与可选 AI 声明正确',
        is_array($manifest) ? json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : 'manifest 无法解析',
        $pass,
        $fail,
    );
    $aiSource = is_file($demoDir . '/src/AiExtension.php') ? file_get_contents($demoDir . '/src/AiExtension.php') : false;
    sstAssert(
        is_string($aiSource) && preg_match('/^\s*(use|require|include)[^\n]*(sandai|sand-ai|AiToolRegistry|AiAgentRegistry|AiKnowledgeService)/mi', $aiSource) !== 1,
        '--with-ai 无 sand-ai 运行期硬依赖',
        'AiExtension 出现 sand-ai 硬引用',
        $pass,
        $fail,
    );
    sstMustRun($php . ' ' . escapeshellarg($demoDir . '/tests/ExampleTest.php'), '生成插件最小自测', $pass, $fail);
    $pgSchema = sstJsonFile($demoDir . '/database/migrations/pgsql/schema-contract.json');
    $mysqlSchema = sstJsonFile($demoDir . '/database/migrations/mysql/schema-contract.json');
    sstAssert(
        is_array($pgSchema) && ($pgSchema['format_version'] ?? null) === 1 && ($pgSchema['dialect'] ?? null) === 'postgres' && isset($pgSchema['namespaces']['sand-demo'])
        && is_array($mysqlSchema) && ($mysqlSchema['format_version'] ?? null) === 1 && ($mysqlSchema['dialect'] ?? null) === 'mysql' && isset($mysqlSchema['namespaces']['sand-demo'])
        && ($pgSchema['namespaces']['sand-demo']['managed_objects'] ?? []) !== []
        && ($pgSchema['namespaces']['sand-demo']['files']['0001']['up']['sha256'] ?? '') !== ''
        && ($mysqlSchema['namespaces']['sand-demo']['managed_objects'] ?? []) !== []
        && ($mysqlSchema['namespaces']['sand-demo']['files']['0001']['down']['sha256'] ?? '') !== '',
        '迁移结构清单根格式正确',
        'schema-contract 缺少 format_version/dialect/namespaces',
        $pass,
        $fail,
    );

    $quoteDir = $workDir . '/quoted/sand-quote';
    sstMustRun(
        $php . ' ' . escapeshellarg($init)
        . ' --app=sand-quote --name=' . escapeshellarg('引用"测试')
        . ' --db=pgsql --with-frontend --with-ai --out=' . escapeshellarg($workDir . '/quoted'),
        '带引号显示名生成骨架',
        $pass,
        $fail,
    );
    $quoteManifest = sstJsonFile($quoteDir . '/manifest.json');
    $quoteAi = is_file($quoteDir . '/src/AiExtension.php') ? file_get_contents($quoteDir . '/src/AiExtension.php') : false;
    sstAssert(
        is_array($quoteManifest) && ($quoteManifest['name'] ?? null) === '引用"测试' && ($quoteManifest['menus'][0]['title'] ?? null) === '引用"测试'
        && is_string($quoteAi) && str_contains($quoteAi, '引用"测试助手'),
        '带引号显示名 JSON 与 PHP 转义正确',
        '显示名转义不符',
        $pass,
        $fail,
    );

    $lines = [];
    $status = sstRun($php . ' ' . escapeshellarg($check) . ' --json ' . escapeshellarg($demoDir), $lines);
    $checkJson = sstJsonOutput($lines);
    sstAssert($status === 0 && is_array($checkJson) && ($checkJson['ok'] ?? false) === true, '校验器 JSON 对生成源码 PASS', implode("\n", $lines), $pass, $fail);

    $pgDir = $workDir . '/pgonly/sand-pg-demo';
    sstMustRun(
        $php . ' ' . escapeshellarg($init) . ' --app=sand-pg-demo --db=pgsql --out=' . escapeshellarg($workDir . '/pgonly'),
        '生成仅 PostgreSQL 插件骨架',
        $pass,
        $fail,
    );
    sstAssert(is_dir($pgDir . '/database/migrations/pgsql') && !file_exists($pgDir . '/database/migrations/mysql/0001_create_record.sql'), '仅 PG 骨架不含 MySQL 迁移', 'MySQL 迁移未被裁剪', $pass, $fail);
    sstMustRun($php . ' ' . escapeshellarg($check) . ' ' . escapeshellarg($pgDir), '仅 PG 骨架校验 PASS', $pass, $fail);

    $mysqlDir = $workDir . '/mysqlonly/sand-mysql-demo';
    sstMustRun(
        $php . ' ' . escapeshellarg($init) . ' --app=sand-mysql-demo --db=mysql --out=' . escapeshellarg($workDir . '/mysqlonly'),
        '生成仅 MySQL 插件骨架',
        $pass,
        $fail,
    );
    sstAssert(is_dir($mysqlDir . '/database/migrations/mysql') && !file_exists($mysqlDir . '/database/migrations/pgsql/0001_create_record.sql'), '仅 MySQL 骨架不含 PG 迁移', 'PG 迁移未被裁剪', $pass, $fail);

    $bareDir = $workDir . '/bare/inventory';
    $bareZip = $workDir . '/inventory-0.1.0.zip';
    sstMustRun(
        $php . ' ' . escapeshellarg($init) . ' --app=inventory --db=pgsql --out=' . escapeshellarg($workDir . '/bare') . ' --zip=' . escapeshellarg($bareZip),
        '裸 slug 插件骨架可生成并打包',
        $pass,
        $fail,
    );
    $bareManifest = sstJsonFile($bareDir . '/manifest.json');
    sstAssert(
        is_array($bareManifest) && ($bareManifest['table_prefix'] ?? null) === 'sand_inventory_',
        '裸 slug 使用宿主统一 sand_ 表前缀',
        is_array($bareManifest) ? (string) ($bareManifest['table_prefix'] ?? 'missing') : 'manifest 无法解析',
        $pass,
        $fail,
    );
    sstMustRun($php . ' ' . escapeshellarg($check) . ' ' . escapeshellarg($bareDir), '裸 slug 骨架校验 PASS', $pass, $fail);

    $zipNames = sstZipNames($demoZip);
    sstAssert(
        in_array('manifest.json', $zipNames, true)
        && in_array('composer.lock', $zipNames, true)
        && in_array('sbom.cdx.json', $zipNames, true)
        && in_array('LICENSE', $zipNames, true)
        && in_array('checksums.json', $zipNames, true)
        && in_array('plugin/sand-demo/src/Service/ExampleService.php', $zipNames, true)
        && in_array('plugin/sand-demo/plugin-web/sand-demo/routes.ts', $zipNames, true),
        '发行 ZIP 根文件、摘要与 plugin/<app>/ 载荷齐全',
        implode(',', array_slice($zipNames, 0, 30)),
        $pass,
        $fail,
    );
    sstAssert(
        count(array_filter($zipNames, static fn(string $name): bool => str_contains($name, '../') || str_contains($name, '/vendor/') || str_contains($name, '/node_modules/'))) === 0,
        '发行 ZIP 无路径穿越、vendor 或 node_modules',
        '发现非法 ZIP 条目',
        $pass,
        $fail,
    );
    sstAssert(
        count(array_filter($zipNames, static fn(string $name): bool => str_starts_with($name, 'plugin/sand-demo/database/migrations/'))) > 0
        && in_array('plugin/sand-demo/database/migrations/pgsql/0001_create_record.sql', $zipNames, true)
        && in_array('plugin/sand-demo/database/migrations/mysql/0001_create_record.sql', $zipNames, true),
        '发行 ZIP 携带声明过的迁移载荷',
        '缺少 migrations ZIP 条目',
        $pass,
        $fail,
    );
    $lines = [];
    $status = sstRun($php . ' ' . escapeshellarg($check) . ' --json ' . escapeshellarg($demoZip), $lines);
    $zipCheck = sstJsonOutput($lines);
    sstAssert($status === 0 && is_array($zipCheck) && ($zipCheck['ok'] ?? false) === true, '校验器对合法发行 ZIP PASS', implode("\n", $lines), $pass, $fail);

    $admissionScript = $workDir . '/admission-check.php';
    file_put_contents($admissionScript, <<<'PHP'
<?php

declare(strict_types=1);

require $argv[1] . '/server/vendor/autoload.php';

$seen = Sandadmin\Module\Package\PackageArchive::inspectStandardRelease($argv[2], null);
echo json_encode([
    'ok' => $seen['manifest'] !== null && $seen['problems'] === [],
    'problems' => $seen['problems'],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
PHP);
    $lines = [];
    $status = sstRun($php . ' ' . escapeshellarg($admissionScript) . ' ' . escapeshellarg($repoRoot) . ' ' . escapeshellarg($demoZip), $lines);
    $admission = sstJsonOutput($lines);
    sstAssert($status === 0 && is_array($admission) && ($admission['ok'] ?? false) === true, '生成 ZIP 通过主干真实包准入', implode("\n", $lines), $pass, $fail);
    $lines = [];
    $status = sstRun($php . ' ' . escapeshellarg($admissionScript) . ' ' . escapeshellarg($repoRoot) . ' ' . escapeshellarg($bareZip), $lines);
    $bareAdmission = sstJsonOutput($lines);
    sstAssert($status === 0 && is_array($bareAdmission) && ($bareAdmission['ok'] ?? false) === true, '裸 slug ZIP 通过主干真实包准入', implode("\n", $lines), $pass, $fail);

    $checkoutDir = $workDir . '/checkout';
    mkdir($checkoutDir, 0755, true);
    sstMustRun('cp -a ' . escapeshellarg($demoDir) . '/. ' . escapeshellarg($checkoutDir) . '/', '准备含 .git 的插件检出', $pass, $fail);
    mkdir($checkoutDir . '/.git', 0755, true);
    file_put_contents($checkoutDir . '/.git/config', "gitmeta\n");
    $checkoutZip = $workDir . '/checkout.zip';
    sstMustRun($php . ' ' . escapeshellarg($init) . ' --package=' . escapeshellarg($checkoutDir) . ' --zip=' . escapeshellarg($checkoutZip), '干净 Git 检出可打包', $pass, $fail);
    $checkoutNames = sstZipNames($checkoutZip);
    sstAssert(count(array_filter($checkoutNames, static fn(string $name): bool => str_contains($name, '/.git/') || str_starts_with($name, '.git/'))) === 0, '发行 ZIP 排除 .git 元数据', implode(',', $checkoutNames), $pass, $fail);
    $checkoutDigest = is_file($checkoutZip) ? hash_file('sha256', $checkoutZip) : false;
    file_put_contents($checkoutDir . '/.env', "SECRET=local\n");
    $lines = [];
    $status = sstRun($php . ' ' . escapeshellarg($init) . ' --package=' . escapeshellarg($checkoutDir) . ' --zip=' . escapeshellarg($checkoutZip), $lines);
    sstAssert(
        $status !== 0 && is_string($checkoutDigest) && hash_file('sha256', $checkoutZip) === $checkoutDigest,
        '.env 拒绝入包且保留已有 ZIP',
        implode("\n", $lines),
        $pass,
        $fail,
    );

    $badChecksumZip = $workDir . '/bad-checksum.zip';
    copy($demoZip, $badChecksumZip);
    $zip = new ZipArchive();
    if ($zip->open($badChecksumZip) === true) {
        $checksumRaw = $zip->getFromName('checksums.json');
        $checksums = is_string($checksumRaw) ? json_decode($checksumRaw, true) : null;
        if (is_array($checksums) && is_array($checksums['files'] ?? null)) {
            $checksums['files']['../../../../etc/passwd'] = str_repeat('0', 64);
            $zip->deleteName('checksums.json');
            $zip->addFromString('checksums.json', json_encode($checksums, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        }
        $zip->close();
    }
    $lines = [];
    $status = sstRun($php . ' ' . escapeshellarg($check) . ' --json ' . escapeshellarg($badChecksumZip), $lines);
    sstAssert($status !== 0 && str_contains(implode("\n", $lines), 'E_CHECKSUM'), '校验清单越界路径被拦截', implode("\n", $lines), $pass, $fail);

    foreach (['sand-probe', 'sand-pg-probe', 'sand-dependent'] as $probe) {
        $lines = [];
        $status = sstRun($php . ' ' . escapeshellarg($check) . ' --json ' . escapeshellarg($probeRoot . '/' . $probe), $lines);
        $probeCheck = sstJsonOutput($lines);
        sstAssert($status === 0 && is_array($probeCheck) && ($probeCheck['ok'] ?? false) === true, '探针插件 PASS ' . $probe, implode("\n", $lines), $pass, $fail);
    }
    $probeManifest = sstJsonFile($probeRoot . '/sand-probe/manifest.json');
    $pgManifest = sstJsonFile($probeRoot . '/sand-pg-probe/manifest.json');
    $dependentManifest = sstJsonFile($probeRoot . '/sand-dependent/manifest.json');
    sstAssert(is_array($probeManifest) && isset($probeManifest['frontend'], $probeManifest['menus']) && is_file($probeRoot . '/sand-probe/plugin-web/sand-probe/index.tsx') && is_file($probeRoot . '/sand-probe/plugin-web/sand-probe/routes.ts'), 'sand-probe 含最小前端、菜单与路由', 'sand-probe 前端声明缺失', $pass, $fail);
    sstAssert(is_array($pgManifest) && ($pgManifest['databases'] ?? null) === ['pgsql'], 'sand-pg-probe 仅声明 PostgreSQL', 'databases 声明不符', $pass, $fail);
    sstAssert(is_array($dependentManifest) && is_string($dependentManifest['requires']['sand-probe'] ?? null), 'sand-dependent 显式依赖 sand-probe', 'requires.sand-probe 缺失', $pass, $fail);

    $lines = [];
    $status = sstRun($php . ' ' . escapeshellarg($check) . ' --json ' . escapeshellarg($probeRoot . '/sand-probe-conflict'), $lines);
    $conflictCheck = sstJsonOutput($lines);
    $codes = [];
    if (is_array($conflictCheck)) {
        foreach (($conflictCheck['errors'] ?? []) as $error) {
            if (is_array($error) && is_string($error['code'] ?? null)) {
                $codes[$error['code']] = true;
            }
        }
    }
    sstAssert(
        $status !== 0 && isset($codes['E_NAME_RESERVED'], $codes['E_PERMISSION_DOMAIN'], $codes['E_ROUTE_DECL']),
        '冲突探针被精准 FAIL',
        '退出码=' . $status . ' 错误码=' . implode(',', array_keys($codes)),
        $pass,
        $fail,
    );

    $badDependency = $workDir . '/bad-dependency';
    sstRemoveTree($badDependency);
    mkdir($badDependency, 0755, true);
    $copyCommand = 'cp -a ' . escapeshellarg($demoDir) . '/. ' . escapeshellarg($badDependency) . '/';
    sstMustRun($copyCommand, '准备非法依赖负例', $pass, $fail);
    $badManifest = sstJsonFile($badDependency . '/manifest.json');
    if (is_array($badManifest)) {
        $badManifest['requires'] = ['sand-other' => '^0.1.0'];
        file_put_contents($badDependency . '/manifest.json', json_encode($badManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }
    $lines = [];
    $status = sstRun($php . ' ' . escapeshellarg($check) . ' --json ' . escapeshellarg($badDependency), $lines);
    sstAssert($status !== 0 && str_contains(implode("\n", $lines), 'E_DEPENDENCY_SYNTAX'), '非法依赖区间被拦截', implode("\n", $lines), $pass, $fail);

    $missingDialect = $workDir . '/missing-dialect';
    mkdir($missingDialect, 0755, true);
    sstMustRun('cp -a ' . escapeshellarg($demoDir) . '/. ' . escapeshellarg($missingDialect) . '/', '准备缺失方言迁移负例', $pass, $fail);
    sstRemoveTree($missingDialect . '/database/migrations/mysql');
    $lines = [];
    $status = sstRun($php . ' ' . escapeshellarg($check) . ' --json ' . escapeshellarg($missingDialect), $lines);
    sstAssert($status !== 0 && str_contains(implode("\n", $lines), '方言目录缺失'), '缺失方言迁移目录被拦截', implode("\n", $lines), $pass, $fail);

    $noMigration = $workDir . '/no-migration';
    mkdir($noMigration, 0755, true);
    sstMustRun('cp -a ' . escapeshellarg($demoDir) . '/. ' . escapeshellarg($noMigration) . '/', '准备无迁移正例', $pass, $fail);
    sstRemoveTree($noMigration . '/database');
    $noMigrationManifest = sstJsonFile($noMigration . '/manifest.json');
    if (is_array($noMigrationManifest)) {
        unset($noMigrationManifest['migrations']);
        file_put_contents($noMigration . '/manifest.json', json_encode($noMigrationManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "
");
    }
    $lines = [];
    $status = sstRun($php . ' ' . escapeshellarg($check) . ' --json ' . escapeshellarg($noMigration), $lines);
    sstAssert($status === 0, '无 migrations 声明的插件不被逼出迁移目录', implode("\n", $lines), $pass, $fail);

    $falseMigration = $workDir . '/false-migration';
    mkdir($falseMigration, 0755, true);
    sstMustRun('cp -a ' . escapeshellarg($demoDir) . '/. ' . escapeshellarg($falseMigration) . '/', '准备非法 migrations 负例', $pass, $fail);
    sstRemoveTree($falseMigration . '/database');
    $falseManifest = sstJsonFile($falseMigration . '/manifest.json');
    if (is_array($falseManifest)) {
        $falseManifest['migrations'] = false;
        file_put_contents($falseMigration . '/manifest.json', json_encode($falseManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "
");
    }
    $lines = [];
    $status = sstRun($php . ' ' . escapeshellarg($check) . ' --json ' . escapeshellarg($falseMigration), $lines);
    sstAssert($status !== 0 && str_contains(implode("\n", $lines), '非法值'), 'migrations 非法值被拦截', implode("\n", $lines), $pass, $fail);

    $lines = [];
    $status = sstRun($php . ' ' . escapeshellarg($init) . ' --app=sand-system --out=' . escapeshellarg($workDir . '/reserved'), $lines);
    sstAssert($status !== 0, '宿主保留词 slug 被脚手架拒绝', implode("\n", $lines), $pass, $fail);

    $badZip = $workDir . '/bad-traversal.zip';
    copy($demoZip, $badZip);
    $zip = new ZipArchive();
    if ($zip->open($badZip) === true) {
        $zip->addFromString('plugin/sand-demo/../evil.txt', "bad\n");
        $zip->close();
    }
    $lines = [];
    $status = sstRun($php . ' ' . escapeshellarg($check) . ' --json ' . escapeshellarg($badZip), $lines);
    sstAssert($status !== 0 && str_contains(implode("\n", $lines), 'E_ZIP_UNSAFE'), 'ZIP 路径穿越被拦截', implode("\n", $lines), $pass, $fail);

    $symlinkZip = $workDir . '/bad-symlink.zip';
    copy($demoZip, $symlinkZip);
    $zip = new ZipArchive();
    if ($zip->open($symlinkZip) === true) {
        $zip->addFromString('evil-link', "bad\n");
        $index = $zip->statName('evil-link')['index'] ?? null;
        if (is_int($index)) {
            $zip->setExternalAttributesIndex($index, ZipArchive::OPSYS_UNIX, 0120777 << 16);
        }
        $zip->close();
    }
    $lines = [];
    $status = sstRun($php . ' ' . escapeshellarg($check) . ' --json ' . escapeshellarg($symlinkZip), $lines);
    sstAssert($status !== 0 && str_contains(implode("\n", $lines), 'E_ZIP_UNSAFE'), 'ZIP 软链接被拦截', implode("\n", $lines), $pass, $fail);

    $lines = [];
    $status = sstRun($php . ' ' . escapeshellarg($check) . ' --json ' . escapeshellarg($workDir . '/not-exists'), $lines);
    sstAssert($status !== 0, '非法输入返回非零退出码', '不存在的输入意外通过', $pass, $fail);

    sstAssert($fail === 0, '自测汇总 0 FAIL', '仍有 ' . $fail . ' 项失败', $pass, $fail);
} catch (Throwable $error) {
    sstFail('自测执行', $error->getMessage(), $fail);
} finally {
    sstRemoveTree($workDir);
}

if ($fail > 0) {
    fwrite(STDERR, "FAIL 插件脚手架自测未通过（{$fail} 项失败，{$pass} 项通过）\n");
    exit(1);
}

echo "PASS 插件脚手架端到端自测通过（{$pass} 项，0 FAIL），临时目录已清理\n";
