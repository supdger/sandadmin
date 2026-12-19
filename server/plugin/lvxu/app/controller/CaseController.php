<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\app\controller;

use plugin\lvxu\app\Permission;
use plugin\lvxu\app\service\CaseStore;
use plugin\lvxu\app\service\LvxuException;
use plugin\lvxu\app\service\LvxuRuntime;
use Sandadmin\Domain\Tenancy\SingleOrgContext;
use Sandadmin\Domain\Idempotency\IdempotencyStore;
use Sandadmin\Http\ApiOutcome;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Ai\DatabasePermissionProbe;
use Sandadmin\Infra\Idempotency\ConnectionIdempotencyStore;
use Webman\Http\Request;
use support\Response;

/** 律序案件后台接口；权限逐次查库，写操作只写本插件案件表。 */
final class CaseController
{
    private const ORG_ID = SingleOrgContext::DEFAULT_ORG_ID;

    public function __construct(
        private readonly ?CaseStore $cases = null,
        private readonly ?DatabasePermissionProbe $permissions = null,
        private readonly ?RequestContextStore $contexts = null,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?\Doctrine\DBAL\Connection $database = null,
    ) {
    }

    #[Permission(null, 'lvxu:case:index')]
    public function index(Request $request, mixed $identity, mixed $registry): Response
    {
        return $this->run($request, 'lvxu:case:index', function (int $actorId, string $requestId) use ($request): array {
            unset($actorId);
            return ApiOutcome::ok($this->caseStore()->search(self::ORG_ID, LvxuHttp::query($request)), $requestId);
        });
    }

    #[Permission(null, 'lvxu:case:create')]
    public function store(Request $request, mixed $identity, mixed $registry): Response
    {
        return $this->runWrite($request, 'lvxu:case:create', function (int $actorId, string $requestId) use ($request): array {
            return ApiOutcome::ok($this->caseStore()->create(self::ORG_ID, $actorId, LvxuHttp::body($request)), $requestId);
        });
    }

    #[Permission(null, 'lvxu:case:index')]
    public function show(Request $request, mixed $identity, mixed $registry, mixed $caseId): Response
    {
        return $this->run($request, 'lvxu:case:index', function (int $actorId, string $requestId) use ($caseId): array {
            unset($actorId);
            return ApiOutcome::ok($this->caseStore()->require(self::ORG_ID, LvxuHttp::pathText($caseId, 'case_id')), $requestId);
        });
    }

    #[Permission(null, 'lvxu:case:update')]
    public function update(Request $request, mixed $identity, mixed $registry, mixed $caseId): Response
    {
        return $this->runWrite($request, 'lvxu:case:update', function (int $actorId, string $requestId) use ($request, $caseId): array {
            return ApiOutcome::ok($this->caseStore()->update(self::ORG_ID, $actorId, LvxuHttp::pathText($caseId, 'case_id'), LvxuHttp::body($request)), $requestId);
        });
    }

    #[Permission(null, 'lvxu:case:delete')]
    public function archive(Request $request, mixed $identity, mixed $registry, mixed $caseId): Response
    {
        return $this->runWrite($request, 'lvxu:case:delete', function (int $actorId, string $requestId) use ($request, $caseId): array {
            return ApiOutcome::ok($this->caseStore()->archive(self::ORG_ID, $actorId, LvxuHttp::pathText($caseId, 'case_id'), LvxuHttp::body($request)), $requestId);
        });
    }


    /** @param callable(int,string):array{status:int,body:array<string,mixed>} $work */
    private function runWrite(Request $request, string $permission, callable $work): Response
    {
        return $this->run($request, $permission, function (int $actorId, string $requestId) use ($request, $work): array {
            return LvxuIdempotency::run($this->connection(), $this->idempotencyStore(), $request, $actorId, $requestId, $work);
        });
    }

    /** @param callable(int,string):array{status:int,body:array<string,mixed>} $work */
    private function run(Request $request, string $permission, callable $work): Response
    {
        $contexts = $this->contexts ?? new RequestContextStore();
        $requestId = $contexts->ensure($request)->requestId;
        try {
            $actor = LvxuHttp::actor($contexts, $request);
            $probe = $this->permissions ?? new DatabasePermissionProbe($this->connection());
            if (!$probe->inOrg(self::ORG_ID, $actor['actor_id']) || !$probe->hasPermission(self::ORG_ID, $actor['actor_id'], $permission)) {
                throw LvxuException::denied();
            }

            return LvxuHttp::send($work($actor['actor_id'], $actor['request_id']));
        } catch (\Throwable $error) {
            return LvxuHttp::send(LvxuHttp::failure($error, $requestId));
        }
    }


    private function idempotencyStore(): IdempotencyStore
    {
        return $this->idempotency ?? new ConnectionIdempotencyStore($this->connection());
    }

    private function caseStore(): CaseStore
    {
        return $this->cases ?? LvxuRuntime::cases();
    }

    private function connection(): \Doctrine\DBAL\Connection
    {
        return $this->database ?? LvxuRuntime::connection();
    }
}
