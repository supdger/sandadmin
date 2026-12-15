<?php

declare(strict_types=1);

namespace plugin\sandoa\app\contract;

/**
 * 与 sand-spatial 的登记表接缝。调用方必须传入自己正在使用的同一 PDO 连接；
 * 本接口不开启、提交或回滚事务，保证登记动作与业务写入同生共死。
 */
interface SpatialUsageBridgeInterface
{
    public function register(\PDO $pdo, int $nodeId, string $resourceType, int $resourceId, string $lockLevel): bool;

    public function release(\PDO $pdo, int $nodeId, string $resourceType, int $resourceId): bool;
}
