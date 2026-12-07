<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 *
 * 雪花节点受控运维入口。status 只读；register/freeze/recover 必须携带
 * 部署控制端证据引用。输出不含连接串、令牌、证书内容或原始异常。
 */

require __DIR__ . '/task-cli-autoload.php';

use app\bootstrap\IdGeneratorGuard;
use Sandadmin\Infra\Id\SnowflakeConfig;
use Sandadmin\Infra\Id\SnowflakeUnavailableException;

if (is_file(dirname(__DIR__) . '/support/gssencmode.php')) {
    require_once dirname(__DIR__) . '/support/gssencmode.php';
}
if (class_exists(\Webman\Config::class)) {
    \Webman\Config::load(dirname(__DIR__) . '/config', ['route', 'container']);
}

$usage = "用法:\n"
    . "  php bin/id-node.php status\n"
    . "  php bin/id-node.php register --evidence=<ref>\n"
    . "  php bin/id-node.php freeze --evidence=<ref>\n"
    . "  php bin/id-node.php recover --evidence=<ref>\n";
$action = $argv[1] ?? '';
if (!in_array($action, ['status', 'register', 'freeze', 'recover'], true)) {
    fwrite(STDERR, $usage);
    exit(2);
}
$evidence = null;
if ($action !== 'status') {
    if (count($argv) !== 3 || !is_string($argv[2]) || !str_starts_with($argv[2], '--evidence=')) {
        fwrite(STDERR, "必须且只能提供一个 --evidence=<ref> 参数，不支持 --force\n");
        exit(2);
    }
    $evidence = substr($argv[2], strlen('--evidence='));
    if ($evidence === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/', $evidence) !== 1) {
        fwrite(STDERR, "证据引用格式非法\n");
        exit(2);
    }
} elseif (count($argv) !== 2) {
    fwrite(STDERR, "status 不接受额外参数\n");
    exit(2);
}

try {
    $idgenConfig = config('idgen', []);
    if (!is_array($idgenConfig)) {
        throw new RuntimeException('配置形状非法');
    }
    $config = SnowflakeConfig::fromArray($idgenConfig);
    $command = IdGeneratorGuard::command($config);
    if ($action === 'status') {
        $rows = $command->status();
        echo json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;
        exit(0);
    }
    if ($evidence === null) {
        throw new RuntimeException('证据引用缺失');
    }
    match ($action) {
        'register' => $command->registerRange($evidence),
        'freeze' => $command->freeze($evidence),
        'recover' => $command->recover($evidence),
    };
    echo json_encode(['status' => 'ok', 'action' => $action], JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(0);
} catch (SnowflakeUnavailableException $error) {
    fwrite(STDERR, 'id-node 操作拒绝：' . $error->reason->value . PHP_EOL);
    exit(1);
} catch (Throwable) {
    fwrite(STDERR, "id-node 操作失败：配置、登记库或见证端不可用\n");
    exit(1);
}
