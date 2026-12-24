#!/usr/bin/env php
<?php

declare(strict_types=1);

// 生产部署基线门禁：防止文档模板重新引入私有附件公开直出、
// Docker 编排漏挂发号见证凭据，或删除持久日志容量保护。
// 用法：php tools/check-production-baseline.php

$root = dirname(__DIR__);
$failures = [];

$read = static function (string $path) use ($root, &$failures): string {
    $full = $root . '/' . $path;
    $content = is_file($full) ? file_get_contents($full) : false;
    if (!is_string($content)) {
        $failures[] = "缺少文件：{$path}";

        return '';
    }

    return $content;
};

$check = static function (bool $ok, string $message) use (&$failures): void {
    if (!$ok) {
        $failures[] = $message;
    }
};

$activeLines = static function (string $content): string {
    $lines = preg_split('/\R/', $content);
    if (!is_array($lines)) {
        return '';
    }
    $active = [];
    foreach ($lines as $line) {
        if (preg_match('/^\s*#/', $line) === 1) {
            continue;
        }
        $active[] = $line;
    }

    return implode("\n", $active);
};

foreach (['docs/deploy/nginx-sandadmin.conf', 'docs/deploy/baota-sandadmin.conf'] as $file) {
    $active = $activeLines($read($file));
    $check(
        preg_match('/location\s*(?:~\*\s*)?[^;\n]*\/uploads\//', $active) !== 1,
        "{$file} 重新引入了 /uploads/ 公开 location",
    );
    $check(
        preg_match('/alias\s+[^;]*server\/runtime\/files\//', $active) !== 1,
        "{$file} 把 server/runtime/files alias 成公开静态目录，绕过附件下载鉴权",
    );
}

$deploymentDoc = $read('DEPLOYMENT.md');
$check(
    !str_contains($deploymentDoc, '需要静态直出时只用') && !str_contains($deploymentDoc, '/uploads/` 只读 alias'),
    'DEPLOYMENT.md 仍残留恢复 /uploads/ 私有附件静态直出的推荐',
);
$check(
    str_contains($deploymentDoc, '必须先删除原有的 `/uploads/` `location`/`alias`'),
    'DEPLOYMENT.md 未写清旧配置升级必须删除 /uploads/ location/alias',
);
$baotaTemplate = $read('docs/deploy/baota-sandadmin.conf');
$check(
    !str_contains($baotaTemplate, 'uploads alias'),
    'docs/deploy/baota-sandadmin.conf 仍引导修改 uploads alias',
);

$compose = $read('docker-compose.prod.yml');
$check(
    preg_match('/\$\{SAND_IDGEN_WITNESS_TLS_DIR:-\/srv\/sandadmin\/idgen-witness\}:\/run\/idgen-witness:ro/', $compose) === 1,
    'docker-compose.prod.yml 缺少发号见证 mTLS 凭据只读挂载 /run/idgen-witness:ro',
);
$check(
    str_contains($compose, 'setup-db-wait.php:/usr/local/bin/setup-db-wait.php:ro'),
    'docker-compose.prod.yml 未把首装数据库就绪等待脚本挂入 setup 容器',
);
$check(
    str_contains($compose, 'MYSQL_PWD=') && str_contains($compose, "--ssl-mode=REQUIRED"),
    'docker-compose.prod.yml 缺少 MySQL 真实 SELECT 1 健康检查',
);
foreach (['require_secure_transport=ON', '--ssl_ca=/run/db-tls/ca.crt', '--ssl_cert=/run/db-tls/server.crt', '--ssl_key=/run/db-tls/server.key'] as $needle) {
    $check(str_contains($compose, $needle), "docker-compose.prod.yml 缺少 MySQL TLS 配置 {$needle}");
}
$composeServices = [];
$inServices = false;
$currentService = null;
foreach (preg_split('/\R/', $compose) ?: [] as $line) {
    if ($line === 'services:') {
        $inServices = true;
        continue;
    }
    if ($inServices && preg_match('/^[A-Za-z0-9_-]+:/', $line) === 1) {
        break;
    }
    if (!$inServices) {
        continue;
    }
    if (preg_match('/^  ([a-z0-9_-]+):\s*$/', $line, $match) === 1) {
        $currentService = $match[1];
        $composeServices[$currentService] = false;
        continue;
    }
    if ($currentService !== null && str_contains($line, 'logging: *sand-logging')) {
        $composeServices[$currentService] = true;
    }
}
$check(
    $composeServices !== [] && !in_array(false, $composeServices, true),
    'docker-compose.prod.yml 有服务没有继承 json-file 大小/份数日志上限',
);

$logConfig = $read('server/config/log.php');
$check(
    substr_count($logConfig, 'SizeRotatingFileHandler::class') === 2,
    'server/config/log.php 的 default/security 通道必须使用 SizeRotatingFileHandler',
);
$check(
    substr_count($logConfig, '2 * 1024 * 1024') === 2,
    'server/config/log.php 缺少应用持久日志单文件 2 MiB 容量上限',
);

$installEnvironment = $read('server/plugin/sandadmin/app/command/InstallEnvironment.php');
$check(
    str_contains($installEnvironment, 'return SetupEnvironment::connectDbal($values);'),
    'sand:install 的 InstallEnvironment::connectDbal 必须复用带 PDO TLS driverOptions 的内核连接',
);
$installCommand = $read('server/plugin/sandadmin/app/command/SandInstallCommand.php');
$check(
    !str_contains($installCommand, 'is_string($password) ? trim($password)')
        && !str_contains($installCommand, 'return trim($value);')
        && str_contains($installCommand, 'assertUsablePassword'),
    'sand:install 仍在裁剪口令或缺少空/纯空白口令校验',
);
$check(
    !str_contains($installCommand, '初始密码只显示') && !str_contains($installCommand, 'InstallEnvironment::generatePassword()'),
    'sand:install 仍会生成并回显初始管理员口令',
);

$setupScript = $read('docker/prod/setup-install.sh');
$check(
    str_contains($setupScript, "tr -d '[:space:]'") && str_contains($setupScript, 'setup-db-wait.php'),
    'setup-install.sh 缺少纯空白口令拒收或数据库就绪等待',
);
$check(
    str_contains($setupScript, 'timeout --kill-after=5 115 php /usr/local/bin/setup-db-wait.php'),
    'setup-install.sh 缺少数据库就绪等待的外部硬超时',
);
$setupWait = $read('docker/prod/setup-db-wait.php');
$check(
    str_contains($setupWait, 'str_replace($dbPassword') && !str_contains($setupWait, 'print_r'),
    'setup-db-wait.php 缺少口令脱敏或存在口令回显风险',
);

$workerCapTest = $read('server/plugin/sandadmin/tests/Unit/Infra/Log/WorkerLogCapTest.php');
$check(
    str_contains($workerCapTest, 'ReflectionProperty') && str_contains($workerCapTest, "'logFileMaxSize'") && str_contains($workerCapTest, '10 * 1024 * 1024'),
    '缺少 workerman.log 内置容量上限回归测试',
);

$worker = $read('server/plugin/sandadmin/src/Infra/Log/LogRetentionWorker.php');
$check(
    str_contains($worker, 'STDOUT_MAX_BYTES = 50 * 1024 * 1024') && str_contains($worker, 'StdoutLogCap::trimIfOversized'),
    'LogRetentionWorker 缺少 stdout.log 50 MiB 容量修剪保护',
);

$productionDoc = $read('docs/deploy-production.md');
$check(
    str_contains($productionDoc, '/run/idgen-witness/ca.crt')
        && str_contains($productionDoc, 'SAND_IDGEN_WITNESS_TLS_DIR'),
    'docs/deploy-production.md 未写清 witness mTLS 凭据目录与容器内路径',
);
$check(
    !str_contains($productionDoc, '已知安装边界') && !str_contains($productionDoc, '不要用 MySQL 做生产首装'),
    'docs/deploy-production.md 仍保留 MySQL 首装不可闭环的旧说明',
);
$check(
    str_contains($productionDoc, '每个滚动文件 2 MiB') && str_contains($productionDoc, 'stdout.log` 由应用内 `log_retention` 进程每秒修剪到 50 MiB'),
    'docs/deploy-production.md 未写清应用持久日志容量上限',
);
$check(
    str_contains($productionDoc, 'chmod 0600 .env.compose')
        && str_contains($productionDoc, "sed -i '/^SAND_ADMIN_/d' .env.compose")
        && str_contains($productionDoc, "sed -i '/^SAND_DB_ROOT_PASSWORD=/d' .env.compose"),
    'docs/deploy-production.md 未写清 .env.compose 0600 与首装临时凭据清理',
);
$check(
    str_contains($productionDoc, 'up -d --wait mysql84') && str_contains($productionDoc, '最多等待 120 秒'),
    'docs/deploy-production.md 未写清 MySQL 健康等待与首装前数据库就绪等待',
);

foreach ([
    'server/plugin/sandadmin/tests/Integration/Infra/Db/InstallerTlsTransportTest.php',
    'server/plugin/sandadmin/tests/Unit/Infra/Log/SizeRotatingFileHandlerTest.php',
    'server/plugin/sandadmin/tests/Unit/Infra/Log/StdoutLogCapTest.php',
    'server/plugin/sandadmin/tests/Unit/App/Command/SandInstallCommandTest.php',
    'server/plugin/sandadmin/tests/Unit/Infra/Deployment/ProductionDeploymentBaselineTest.php',
    'tests/prod-compose-template-test.sh',
] as $testFile) {
    $check(is_file($root . '/' . $testFile), "缺少生产基线回归测试 {$testFile}");
}

$fileHttpTest = $read('server/plugin/sandadmin/tests/Unit/Application/File/FileHttpTest.php');
$check(
    str_contains($fileHttpTest, 'testPrivateDownloadDeniesUnrelatedActor'),
    '缺少私有附件无权访问 403 回归测试',
);

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, "FAIL {$failure}\n");
    }
    exit(1);
}

echo "PASS 生产部署基线：附件鉴权、witness 挂载、MySQL TLS、日志容量保护齐备\n";
exit(0);
