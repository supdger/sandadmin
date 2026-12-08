<?php
/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

/**
 * 查看死信任务分页（系统视角）。
 *
 * 用法：php bin/task-dead-list.php [page] [page_size]
 */
declare(strict_types=1);

require __DIR__ . '/task-cli-autoload.php';

$page = max(1, (int) ($argv[1] ?? 1));
$pageSize = min(100, max(1, (int) ($argv[2] ?? 20)));
$boot = \Sandadmin\Task\TaskCli::boot(dirname(__DIR__));
if (isset($boot['error'])) {
    fwrite(STDERR, '启动失败: ' . $boot['error'] . "\n");
    exit(1);
}

$result = $boot['runtime']->store->searchDead($page, $pageSize);
$items = [];
foreach ($result->items as $task) {
    $items[] = \Sandadmin\Task\TaskHttp::task($task);
}
echo json_encode([
    'items' => $items,
    'total' => $result->total,
    'page' => $result->page,
    'page_size' => $result->pageSize,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
exit(0);
