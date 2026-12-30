<?php
/**
 * Start file for windows
 */
chdir(__DIR__);
require_once __DIR__ . '/vendor/autoload.php';

use Dotenv\Dotenv;
use Sandadmin\Bootstrap\KernelApp as App;
use Workerman\Worker;

ini_set('display_errors', 'on');
error_reporting(E_ALL);

$setupLayout = \Sandadmin\Module\Setup\SetupLayout::fromServerRoot(base_path(false));
if (class_exists('Dotenv\Dotenv') && file_exists($setupLayout->envFile)) {
    $envDirectory = dirname($setupLayout->envFile);
    $envName = basename($setupLayout->envFile);
    if (method_exists('Dotenv\Dotenv', 'createUnsafeImmutable')) {
        Dotenv::createUnsafeImmutable($envDirectory, $envName)->load();
    } else {
        Dotenv::createMutable($envDirectory, $envName)->load();
    }
}

// .env 加载之后、配置与子进程拉起之前：未显式设置时默认关闭 libpq GSSAPI 协商。
// 注意：composer install 会按 webman-framework 骨架覆盖本文件；真正的持久覆盖
// 由子进程 onWorkerStart 加载的 support/bootstrap.php 中同一注入保证。
require_once __DIR__ . '/support/gssencmode.php';

App::loadAllConfig(['route']);

$errorReporting = config('app.error_reporting');
if (isset($errorReporting)) {
    error_reporting($errorReporting);
}

$runtimeProcessPath = runtime_path() . DIRECTORY_SEPARATOR . '/windows';
$paths = [
    $runtimeProcessPath,
    runtime_path('logs'),
    runtime_path('views')
];
foreach ($paths as $path) {
    if (!is_dir($path)) {
        mkdir($path, 0777, true);
    }
}

$processFiles = [];
if (config('server.listen')) {
    $processFiles[] = __DIR__ . DIRECTORY_SEPARATOR . 'start.php';
}
foreach (config('process', []) as $processName => $config) {
    $processFiles[] = write_process_file($runtimeProcessPath, $processName, '');
}

$blockedPlugins = \Sandadmin\Bootstrap\PluginActivation::blocked(\Sandadmin\Bootstrap\KernelLocationGuard::assert(base_path()));
foreach (config('plugin', []) as $firm => $projects) {
    if (isset($blockedPlugins[$firm])) {
        continue;
    }
    foreach ($projects as $name => $project) {
        if (!is_array($project)) {
            continue;
        }
        foreach ($project['process'] ?? [] as $processName => $config) {
            $processFiles[] = write_process_file($runtimeProcessPath, $processName, "$firm.$name");
        }
    }
    foreach ($projects['process'] ?? [] as $processName => $config) {
        $processFiles[] = write_process_file($runtimeProcessPath, $processName, $firm);
    }
}

function write_process_file($runtimeProcessPath, $processName, $firm): string
{
    $processParam = $firm ? "plugin.$firm.$processName" : $processName;
    $configParam = $firm ? "config('plugin.$firm.process')['$processName']" : "config('process')['$processName']";
    // runtime 目录可外置在宿主树外（SANDADMIN_RUNTIME_DIR），脚本里的 autoload
    // 必须嵌 server 根 vendor 的绝对路径，不能按 __DIR__ 相对层级回推。
    $autoloadFile = var_export(__DIR__ . '/vendor/autoload.php', true);
    $fileContent = <<<EOF
<?php
require_once $autoloadFile;

use Workerman\Worker;
use Workerman\Connection\TcpConnection;
use Webman\Config;
use Sandadmin\Bootstrap\KernelApp as App;

ini_set('display_errors', 'on');
error_reporting(E_ALL);

if (is_callable('opcache_reset')) {
    opcache_reset();
}

App::loadAllConfig(['route']);

if (!\$appConfigFile = config_path('app.php')) {
    throw new RuntimeException('Config file not found: app.php');
}
\$appConfig = \\Sandadmin\\Infra\\AssemblyConfig::snapshot() !== null
    ? \\Sandadmin\\Infra\\AssemblyConfig::readFile(\$appConfigFile)
    : require \$appConfigFile;
if (\$timezone = \$appConfig['default_timezone'] ?? '') {
    date_default_timezone_set(\$timezone);
}

worker_start('$processParam', $configParam);

if (DIRECTORY_SEPARATOR != "/") {
    Worker::\$logFile = config('server')['log_file'] ?? Worker::\$logFile;
    TcpConnection::\$defaultMaxPackageSize = config('server')['max_package_size'] ?? 10*1024*1024;
}

Worker::runAll();

EOF;
    $processFile = $runtimeProcessPath . DIRECTORY_SEPARATOR . "start_$processParam.php";
    file_put_contents($processFile, $fileContent);
    return $processFile;
}

if ($monitorConfig = config('process.monitor.constructor')) {
    $monitorHandler = config('process.monitor.handler');
    $monitor = new $monitorHandler(...array_values($monitorConfig));
}

function popen_processes($processFiles)
{
    // 数组命令由 PHP 逐参数转义，server 或 runtime 路径含空格时不需要手工 quoting。
    $command = array_merge([PHP_BINARY], $processFiles);
    $descriptorspec = [STDIN, STDOUT, STDOUT];
    $resource = proc_open($command, $descriptorspec, $pipes, null, null, ['bypass_shell' => true]);
    if (!$resource) {
        exit('Can not execute ' . implode(' ', $command) . "\r\n");
    }
    return $resource;
}

$resource = popen_processes($processFiles);
echo "\r\n";
while (1) {
    sleep(1);
    if (!empty($monitor) && $monitor->checkAllFilesChange()) {
        $status = proc_get_status($resource);
        $pid = $status['pid'];
        shell_exec("taskkill /F /T /PID $pid");
        proc_close($resource);
        $resource = popen_processes($processFiles);
    }
}
