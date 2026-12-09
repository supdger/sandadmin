<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Module\Org\DeptDeletion;
use Sandadmin\Module\Org\DeptRepository;
use Sandadmin\Module\Org\DeptService;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgIdempotency;
use Sandadmin\Module\Org\RoleRepository;
use Sandadmin\Module\Org\UserRepository;

require __DIR__ . '/../../../../vendor/autoload.php';

if ($argc < 6) {
    exit(1);
}
[, $url, $deptId, $parentId, $baseVersion, $actorId] = $argv;
try {
    $connection = DriverManager::getConnection(DatabaseUrlParser::parse($url));
    $deletion = new DeptDeletion($connection, new DeptRepository($connection), new UserRepository($connection), new RoleRepository($connection));
    $service = new DeptService($connection, $deletion, new OrgAudit($connection), new OrgIdempotency(null));
    $service->update(
        (int) $deptId,
        ['name' => '并发移动', 'parent_id' => (int) $parentId, 'base_version' => $baseVersion],
        new OrgActor((int) $actorId, '并发操作人', null, false, []),
        'req-dept-race-' . $deptId,
        '127.0.0.1',
        null,
    );
    $connection->close();
    exit(0);
} catch (OrgException) {
    exit(2);
} catch (Throwable $error) {
    fwrite(STDERR, $error::class . ': ' . $error->getMessage() . "\n");
    exit(1);
}
