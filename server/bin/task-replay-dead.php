<?php

declare(strict_types=1);
/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

/**
 * 重放一条或多条死信任务。
 *
 * 用法：php bin/task-replay-dead.php <task_id> [task_id...]
 */
require __DIR__ . '/task-cli-autoload.php';

$ids = array_values(array_unique(array_filter(array_slice($argv, 1), static fn (mixed $value): bool => is_string($value) && $value !== '')));
if ($ids === []) {
    fwrite(STDERR, "用法：php bin/task-replay-dead.php <task_id> [task_id...]\n");
    exit(2);
}

$boot = \Sandadmin\Task\TaskCli::boot(dirname(__DIR__));
if (isset($boot['error'])) {
    fwrite(STDERR, '启动失败: ' . $boot['error'] . "\n");
    exit(1);
}

$now = (new \Sandadmin\Task\SystemClock())->now();
$count = $boot['runtime']->store->replayDeadMany($ids, $now);
echo json_encode([
    'requested' => count($ids),
    'replayed' => $count,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
exit($count === count($ids) ? 0 : 1);
