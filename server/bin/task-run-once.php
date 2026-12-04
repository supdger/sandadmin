<?php
/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

/**
 * 手动执行一轮任务认领（调试/运维用；正式环境由 task_worker 进程周期执行）。
 * 有任务执行完输出其终态 JSON，无可认领任务输出 null。
 */
declare(strict_types=1);

require __DIR__ . '/task-cli-autoload.php';

$out = new \Sandadmin\Infra\Cli\CliOutput();

$boot = \Sandadmin\Task\TaskCli::boot(dirname(__DIR__));
if (isset($boot['error'])) {
    $out->error('启动失败: ' . $boot['error']);
    exit(1);
}

$task = $boot['runtime']->executor->tick();
if ($task === null) {
    $out->line('null');
    exit(0);
}

$out->json(\Sandadmin\Task\TaskHttp::task($task));
exit(0);
