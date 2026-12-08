<?php
/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

/**
 * 按 public_id 查看任务详情（系统视角，可见全部）。
 *
 * 用法：php bin/task-show.php <task_id>
 */
declare(strict_types=1);

require __DIR__ . '/task-cli-autoload.php';

$out = new \Sandadmin\Infra\Cli\CliOutput();

$taskId = $argv[1] ?? '';
if ($taskId === '') {
    $out->error('用法：php bin/task-show.php <task_id>');
    exit(2);
}

$boot = \Sandadmin\Task\TaskCli::boot(dirname(__DIR__));
if (isset($boot['error'])) {
    $out->error('启动失败: ' . $boot['error']);
    exit(1);
}

$outcome = \Sandadmin\Task\TaskHttp::show(
    $boot['runtime']->store,
    \Sandadmin\Task\TaskActor::system(),
    $taskId,
    'cli',
);

http_response_code($outcome['status']);
$out->json($outcome['body']);
exit($outcome['status'] === 200 ? 0 : 1);
