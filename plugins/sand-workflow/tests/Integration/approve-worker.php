<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use SandWorkflow\Exception\WorkflowException;
use SandWorkflow\Infra\SnowflakeGenerator;
use SandWorkflow\Infra\SystemClock;
use SandWorkflow\Infra\WorkflowStore;
use SandWorkflow\Service\WorkflowEngine;

require dirname(__DIR__) . '/bootstrap.php';

[$script, $driver, $taskIdText, $actorText, $requestId, $nodeText, $startText] = $argv;
if ($driver === 'pgsql') {
    $connection = DriverManager::getConnection([
        'driver' => 'pdo_pgsql',
        'host' => getenv('SAND_WORKFLOW_PG_HOST') ?: '127.0.0.1',
        'port' => (int) (getenv('SAND_WORKFLOW_PG_PORT') ?: 15432),
        'dbname' => getenv('SAND_WORKFLOW_PG_DB') ?: 'sandwf',
        'user' => getenv('SAND_WORKFLOW_PG_USER') ?: 'postgres',
        'password' => getenv('SAND_WORKFLOW_PG_PASSWORD') ?: 'postgres',
    ]);
} else {
    $connection = DriverManager::getConnection([
        'driver' => 'pdo_mysql',
        'host' => getenv('SAND_WORKFLOW_MYSQL_HOST') ?: '127.0.0.1',
        'port' => (int) (getenv('SAND_WORKFLOW_MYSQL_PORT') ?: 13306),
        'dbname' => getenv('SAND_WORKFLOW_MYSQL_DB') ?: 'sandwf',
        'user' => getenv('SAND_WORKFLOW_MYSQL_USER') ?: 'root',
        'password' => getenv('SAND_WORKFLOW_MYSQL_PASSWORD') ?: 'root',
        'charset' => 'utf8mb4',
    ]);
}
$startAt = (float) $startText;
while (microtime(true) < $startAt) {
    usleep(500);
}
$engine = new WorkflowEngine($connection, new WorkflowStore($connection), new SnowflakeGenerator((int) $nodeText), new SystemClock());
try {
    $engine->approve(10, (int) $taskIdText, (int) $actorText, '并发审批', $requestId);
    echo "success\n";
} catch (WorkflowException $error) {
    echo $error::class . ':' . $error->errorCode() . "\n";
} catch (Throwable $error) {
    echo $error::class . ':' . $error->getMessage() . "\n";
}
