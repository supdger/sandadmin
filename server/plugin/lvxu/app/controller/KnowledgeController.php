<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\app\controller;

use plugin\lvxu\app\Permission;
use plugin\lvxu\app\service\KnowledgeDocumentService;
use plugin\lvxu\app\service\LvxuException;
use plugin\lvxu\app\service\LvxuRuntime;
use Sandadmin\Domain\Tenancy\SingleOrgContext;
use Sandadmin\Domain\Idempotency\IdempotencyStore;
use Sandadmin\Http\ApiOutcome;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Ai\DatabasePermissionProbe;
use Sandadmin\Infra\Idempotency\ConnectionIdempotencyStore;
use Sandadmin\Module\Ai\AiKnowledgeService;
use Webman\Http\Request;
use support\Response;

/** 律序法规与案卷知识库接口；入库和检索都被限制在 lvxu 两个作用域。 */
final class KnowledgeController
{
    private const ORG_ID = SingleOrgContext::DEFAULT_ORG_ID;

    public function __construct(
        private readonly ?AiKnowledgeService $knowledge = null,
        private readonly ?DatabasePermissionProbe $permissions = null,
        private readonly ?RequestContextStore $contexts = null,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?\Doctrine\DBAL\Connection $database = null,
    ) {
    }

    #[Permission(null, 'lvxu:knowledge:create')]
    public function store(Request $request, mixed $identity, mixed $registry): Response
    {
        return $this->runWrite($request, 'lvxu:knowledge:create', function (int $actorId, string $requestId) use ($request): array {
            unset($actorId);
            return ApiOutcome::ok($this->documents()->store(self::ORG_ID, LvxuHttp::body($request)), $requestId);
        });
    }

    #[Permission(null, 'lvxu:knowledge:search')]
    public function search(Request $request, mixed $identity, mixed $registry): Response
    {
        return $this->run($request, 'lvxu:knowledge:search', function (int $actorId, string $requestId) use ($request): array {
            unset($actorId);
            $input = LvxuHttp::query($request);
            if ($input === []) {
                $input = LvxuHttp::body($request);
            }

            return ApiOutcome::ok($this->documents()->search(self::ORG_ID, $input), $requestId);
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


    private function connection(): \Doctrine\DBAL\Connection
    {
        return $this->database ?? LvxuRuntime::connection();
    }

    private function documents(): KnowledgeDocumentService
    {
        return new KnowledgeDocumentService($this->knowledge ?? LvxuRuntime::ai()->knowledge);
    }
}
