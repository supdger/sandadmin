#!/usr/bin/env php
<?php

declare(strict_types=1);

use PlcAcceptance\FixtureBuilder;
use PlcAcceptance\OracleWorld;
use PlcAcceptance\RealWorld;
use PlcAcceptance\Runner;

require_once __DIR__ . '/src/Core.php';
require_once __DIR__ . '/src/FixtureBuilder.php';
require_once __DIR__ . '/src/OracleWorld.php';
require_once __DIR__ . '/src/RealWorld.php';
require_once __DIR__ . '/src/Scenarios.php';

function plcUsage(): string
{
    return <<<'TEXT'
用法：
  php tests/acceptance/plugin-lifecycle/run.php --mode=self-check [--scenario=id] [--report=FILE]
  php tests/acceptance/plugin-lifecycle/run.php --mode=matrix [--driver=all|pgsql15|pgsql17|mysql84] [--scenario=id] [--report=FILE]

说明：
  self-check 用 N00 内存参照实现完整跑九个场景，验证场景、夹具、断言和报告链。
  matrix 连接真实服务、CLI、数据库与文件系统，stdout 最后一律输出机器可读 JSON；
  进度写 stderr。FAIL 退出码 1，参数错误 2；仅有 PASS/SKIP 时退出码 0。

matrix 环境变量（无前缀为默认，三库可用 SAND_PLC_PGSQL15_、SAND_PLC_PGSQL17_、
SAND_PLC_MYSQL84_ 前缀分别覆盖）：
  BASE_URL                 管理服务地址，如 http://127.0.0.1:8791
  DB_URL                   验收数据库连接串（必须是可丢弃测试库）
  AUTH_HEADER              完整认证头；或用 COOKIE / CSRF_TOKEN
  CLI_BIN                  离线包 CLI；也可用 CLI_INSTALL_COMMAND 等模板逐项覆盖
  CLI_INSTALL_COMMAND      CLI 模板；ENABLE/DISABLE/UPGRADE/UNINSTALL/RECOVER/REQUEST 同理
                           占位符 {plugin} {version} {package} {signature} {key} {request_id}；
                           契约 CLI 最后一行须输出 JSON 申请记录，缺输出会如实 FAIL
  PLUGIN_ROOT              已装配插件目录（文件缺失故障注入用）
  SERVER_ROOT              服务根目录（装配摘要故障注入用）
  FAULT_HOOK_URL           测试环境租约故障注入钩子
  PURGE_OFFLINE_COMMAND    离线清理命令模板，占位符 {plugin} {approved} {recovery_point}；
                           须输出 affected_objects/host_tables_intact/error_code JSON
  SUDO_CREDENTIAL          网页二次验证口令；SUDO_METHOD 默认 password
TEXT;
}

/** @return array<string, mixed> */
function plcArgs(array $argv): array
{
    $args = ['mode' => 'self-check', 'driver' => 'all', 'scenario' => null, 'report' => null];
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--help' || $arg === '-h') {
            $args['help'] = true;
            continue;
        }
        if (!str_starts_with($arg, '--')) {
            $args['invalid'] = $arg;
            continue;
        }
        $parts = explode('=', substr($arg, 2), 2);
        if (count($parts) !== 2 || !array_key_exists($parts[0], $args)) {
            $args['invalid'] = $arg;
            continue;
        }
        $args[$parts[0]] = $parts[1];
    }

    return $args;
}

/** @return list<string> */
function plcFixtureProblems(FixtureBuilder $fixtures): array
{
    $problems = $fixtures->validate();
    foreach (['main', 'base', 'dependent'] as $key) {
        foreach ($fixtures->versions($key) as $version) {
            try {
                $package = $fixtures->package($key, $version);
                $zip = new ZipArchive();
                if ($zip->open($package['zip']) !== true) {
                    $problems[] = '夹具 ZIP 无法打开：' . $key . '@' . $version;
                    continue;
                }
                foreach (['manifest.json', 'composer.lock', 'sbom.cdx.json', 'LICENSE'] as $required) {
                    if ($zip->statName($required) === false) {
                        $problems[] = '夹具 ZIP 缺 ' . $required . '：' . $key . '@' . $version;
                    }
                }
                $app = $fixtures->app($key);
                foreach (['src/Probe.php', 'contract/openapi.yaml', 'database/migrations/pgsql/schema-contract.json', 'database/migrations/mysql/schema-contract.json'] as $required) {
                    if ($zip->statName('plugin/' . $app . '/' . $required) === false) {
                        $problems[] = '夹具 ZIP 缺 plugin 载荷 ' . $required . '：' . $key . '@' . $version;
                    }
                }
                $zip->close();
                $sidecar = json_decode((string) file_get_contents($package['signature']), true);
                if (!is_array($sidecar) || ($sidecar['alg'] ?? null) !== 'Ed25519' || !is_string($sidecar['sig'] ?? null)) {
                    $problems[] = '夹具签名侧车不合法：' . $key . '@' . $version;
                }
                if (preg_match('/^[a-f0-9]{64}$/', $package['sha256']) !== 1) {
                    $problems[] = '夹具 SHA-256 不合法：' . $key . '@' . $version;
                }
            } catch (Throwable $error) {
                $problems[] = '夹具构建失败 ' . $key . '@' . $version . '：' . $error->getMessage();
            }
        }
    }

    return array_values(array_unique($problems));
}

/** @param list<PlcAcceptance\Result> $results */
function plcReport(string $mode, string $driver, array $results, array $preflight): array
{
    $counts = ['PASS' => 0, 'FAIL' => 0, 'SKIP' => 0];
    foreach ($results as $result) {
        $counts[$result->status] = ($counts[$result->status] ?? 0) + 1;
    }

    return [
        'suite' => 'sandadmin-plugin-lifecycle-blackbox',
        'contract_version' => '1.0.0',
        'mode' => $mode,
        'driver' => $driver,
        'generated_at' => gmdate('c'),
        'summary' => [
            'pass' => $counts['PASS'],
            'fail' => $counts['FAIL'],
            'skip' => $counts['SKIP'],
            'preflight_problems' => count($preflight),
        ],
        'preflight' => $preflight,
        'scenarios' => array_map(static fn (PlcAcceptance\Result $result): array => $result->toArray(), $results),
    ];
}

/** @param array<string,mixed> $report */
function plcEmitReport(array $report, ?string $file): void
{
    $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($json)) {
        throw new RuntimeException('报告 JSON 编码失败');
    }
    if ($file !== null && $file !== '') {
        file_put_contents($file, $json . "\n");
    }
    echo $json . "\n";
}

$args = plcArgs($_SERVER['argv']);
if (($args['help'] ?? false) === true) {
    echo plcUsage();
    exit(0);
}
if (isset($args['invalid']) || !in_array($args['mode'], ['self-check', 'matrix'], true)) {
    fwrite(STDERR, plcUsage());
    exit(2);
}
$drivers = match ((string) $args['driver']) {
    'all' => ['pgsql15', 'pgsql17', 'mysql84'],
    'pgsql15' => ['pgsql15'],
    'pgsql17' => ['pgsql17'],
    'mysql84' => ['mysql84'],
    default => [],
};
if ($drivers === []) {
    fwrite(STDERR, "未知 driver：{$args['driver']}\n" . plcUsage());
    exit(2);
}
$only = null;
if (is_string($args['scenario']) && $args['scenario'] !== '') {
    $only = array_values(array_filter(array_map('trim', explode(',', $args['scenario']))));
}

$fixtures = new FixtureBuilder();
$runner = new Runner(\PlcAcceptance\plcScenarios());
if ($only !== null) {
    $valid = array_map(static fn (PlcAcceptance\ScenarioInterface $scenario): string => $scenario->id(), \PlcAcceptance\plcScenarios());
    $unknown = array_values(array_diff($only, $valid));
    if ($unknown !== []) {
        fwrite(STDERR, '未知 scenario：' . implode(',', $unknown) . "\n");
        exit(2);
    }
}
$allReports = [];
$failed = false;
try {
    foreach ($drivers as $driver) {
        fwrite(STDERR, "[plc] mode={$args['mode']} driver={$driver} 开始\n");
        $preflight = $driver === $drivers[0] ? plcFixtureProblems($fixtures) : [];
        if ($args['mode'] === 'self-check') {
            $world = new OracleWorld($driver, $fixtures);
        } else {
            $world = new RealWorld($driver, RealWorld::envForDriver($driver, getenv()), $fixtures);
        }
        $results = $runner->run($world, $fixtures, $only);
        foreach ($results as $result) {
            fwrite(STDERR, sprintf("[plc] %s %-32s %-4s %dms checks=%d%s\n", $driver, $result->scenario, $result->status, $result->durationMs, $result->checks, $result->status === 'PASS' ? '' : ' - ' . $result->message));
        }
        $report = plcReport((string) $args['mode'], $driver, $results, $preflight);
        $allReports[] = $report;
        if ($report['summary']['fail'] > 0 || $report['summary']['preflight_problems'] > 0) {
            $failed = true;
        }
    }
} finally {
    $fixtures->cleanup();
}

$output = count($allReports) === 1
    ? $allReports[0]
    : [
        'suite' => 'sandadmin-plugin-lifecycle-blackbox',
        'contract_version' => '1.0.0',
        'mode' => $args['mode'],
        'driver' => $args['driver'],
        'generated_at' => gmdate('c'),
        'summary' => [
            'pass' => array_sum(array_column(array_column($allReports, 'summary'), 'pass')),
            'fail' => array_sum(array_column(array_column($allReports, 'summary'), 'fail')),
            'skip' => array_sum(array_column(array_column($allReports, 'summary'), 'skip')),
            'preflight_problems' => array_sum(array_column(array_column($allReports, 'summary'), 'preflight_problems')),
        ],
        'drivers' => $allReports,
    ];
plcEmitReport($output, is_string($args['report']) ? $args['report'] : null);
exit($failed ? 1 : 0);
