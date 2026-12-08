<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Application\Security\ClientIpResolver;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Infra\Db\DatabaseFailure;
use Sandadmin\Infra\Db\VerifiedDatabaseSubject;
use Sandadmin\Module\Dict\DictException;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgInput;
use support\Request;
use support\Response;
use Throwable;

/** 选项组与选项。 */
final class DictController
{
    private readonly RequestContextStore $contexts;

    public function __construct(?RequestContextStore $contexts = null)
    {
        $this->contexts = $contexts ?? new RequestContextStore();
    }

    public function index(Request $request): Response
    {
        return $this->run($request, PermissionRegistry::DICT_INDEX, function (BizKernel $kernel, OrgActor $actor, Request $request, string $requestId): array {
            $keyword = $this->query($request)['keyword'] ?? null;
            $keyword = is_string($keyword) ? $keyword : null;
            $routing = $kernel->hostRouting();
            if ($routing === null || $actor->userId <= 0) {
                return ApiOutcome::ok($kernel->dicts->listTypes($keyword), $requestId);
            }
            $use = $kernel->beginDatabaseUse();
            try {
                $use->bindSubject(VerifiedDatabaseSubject::forUser($actor->userId));
                $result = $routing->read($use, fn ($reader): array => $kernel->dicts->listTypesRead($keyword, $reader));

                return ApiOutcome::ok($result, $requestId);
            } finally {
                $use->close();
            }
        });
    }

    public function show(Request $request, string $type_id): Response
    {
        return $this->run($request, PermissionRegistry::DICT_INDEX, fn (BizKernel $kernel, OrgActor $actor, Request $request, string $requestId): array => ApiOutcome::ok($kernel->dicts->showType(OrgInput::pathId($type_id, 'type_id')), $requestId));
    }

    public function store(Request $request): Response
    {
        return $this->run($request, PermissionRegistry::DICT_CREATE, fn (BizKernel $kernel, OrgActor $actor, Request $request, string $requestId): array => ApiOutcome::ok($kernel->dicts->createType($this->body($request), $actor, $requestId, ClientIpResolver::clientIp($request), $this->device($request), $this->idempotencyKey($request)), $requestId));
    }

    public function update(Request $request, string $type_id): Response
    {
        return $this->run($request, PermissionRegistry::DICT_UPDATE, fn (BizKernel $kernel, OrgActor $actor, Request $request, string $requestId): array => ApiOutcome::ok($kernel->dicts->updateType(OrgInput::pathId($type_id, 'type_id'), $this->body($request), $actor, $requestId, ClientIpResolver::clientIp($request), $this->device($request)), $requestId));
    }

    public function destroy(Request $request, string $type_id): Response
    {
        return $this->run($request, PermissionRegistry::DICT_DELETE, function (BizKernel $kernel, OrgActor $actor, Request $request, string $requestId) use ($type_id): array {
            $kernel->dicts->removeType(OrgInput::pathId($type_id, 'type_id'), $actor, $requestId, ClientIpResolver::clientIp($request), $this->device($request));

            return ApiOutcome::ok(new \stdClass(), $requestId);
        });
    }

    public function storeItem(Request $request, string $type_id): Response
    {
        return $this->run($request, PermissionRegistry::DICT_CREATE, fn (BizKernel $kernel, OrgActor $actor, Request $request, string $requestId): array => ApiOutcome::ok($kernel->dicts->createItem(OrgInput::pathId($type_id, 'type_id'), $this->body($request), $actor, $requestId, ClientIpResolver::clientIp($request), $this->device($request), $this->idempotencyKey($request)), $requestId));
    }

    public function updateItem(Request $request, string $item_id): Response
    {
        return $this->run($request, PermissionRegistry::DICT_UPDATE, fn (BizKernel $kernel, OrgActor $actor, Request $request, string $requestId): array => ApiOutcome::ok($kernel->dicts->updateItem(OrgInput::pathId($item_id, 'item_id'), $this->body($request), $actor, $requestId, ClientIpResolver::clientIp($request), $this->device($request)), $requestId));
    }

    public function destroyItem(Request $request, string $item_id): Response
    {
        return $this->run($request, PermissionRegistry::DICT_DELETE, function (BizKernel $kernel, OrgActor $actor, Request $request, string $requestId) use ($item_id): array {
            $kernel->dicts->removeItem(OrgInput::pathId($item_id, 'item_id'), $actor, $requestId, ClientIpResolver::clientIp($request), $this->device($request));

            return ApiOutcome::ok(new \stdClass(), $requestId);
        });
    }

    public function itemStatus(Request $request, string $item_id): Response
    {
        return $this->run($request, PermissionRegistry::DICT_UPDATE, function (BizKernel $kernel, OrgActor $actor, Request $request, string $requestId) use ($item_id): array {
            $kernel->dicts->setItemStatus(OrgInput::pathId($item_id, 'item_id'), OrgInput::status($this->body($request)), $actor, $requestId, ClientIpResolver::clientIp($request), $this->device($request));

            return ApiOutcome::ok(new \stdClass(), $requestId);
        });
    }

    public function sortItems(Request $request): Response
    {
        return $this->run($request, PermissionRegistry::DICT_UPDATE, function (BizKernel $kernel, OrgActor $actor, Request $request, string $requestId): array {
            $body = $this->body($request);
            $typeId = OrgInput::requiredId($body, 'type_id');
            $kernel->dicts->sortItems($typeId, OrgInput::idList($body, 'item_ids', true), $actor, $requestId, ClientIpResolver::clientIp($request), $this->device($request));

            return ApiOutcome::ok(new \stdClass(), $requestId);
        });
    }

    /**
     * @param callable(BizKernel, OrgActor, Request, string): array{status: int, body: array<string, mixed>} $work
     */
    private function run(Request $request, string $permission, callable $work): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if ($kernel === null) {
                return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, '系统出了点问题，请稍后再试', [], $requestId));
            }
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                throw OrgException::unauthenticated();
            }
            if (!$actor->can($permission)) {
                throw OrgException::denied();
            }

            return $this->send($work($kernel, $actor, $request, $requestId));
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (DictException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (DatabaseFailure $error) {
            $message = $error->category === 'WRITE_OUTCOME_UNKNOWN'
                ? '写入结果暂时无法确认，请不要重复提交，稍后用原幂等键查询'
                : '数据库暂时不可用，请稍后再试';
            $response = $this->send(ApiOutcome::fail(503, $error->category, $message, [], $requestId));

            return $response->withHeader('Retry-After', '1');
        } catch (Throwable $error) {
            error_log('DictController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, '系统出了点问题，请稍后再试', [], $requestId));
        }
    }

    /** @return array<string, mixed> */
    private function query(Request $request): array
    {
        $query = $request->get();

        return is_array($query) ? $this->stringKeys($query) : [];
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        $body = $request->post();

        return is_array($body) ? $this->stringKeys($body) : [];
    }

    /**
     * @param array<mixed> $raw
     *
     * @return array<string, mixed>
     */
    private function stringKeys(array $raw): array
    {
        $result = [];
        foreach ($raw as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    private function idempotencyKey(Request $request): ?string
    {
        $key = $request->header('idempotency-key');

        return is_string($key) ? $key : null;
    }

    private function device(Request $request): ?string
    {
        $agent = $request->header('user-agent');

        return is_string($agent) ? mb_substr($agent, 0, 64) : null;
    }

    /** @param array{status: int, body: array<string, mixed>} $outcome */
    private function send(array $outcome): Response
    {
        $requestId = $outcome['body']['request_id'] ?? '';

        return new Response(
            $outcome['status'],
            ['Content-Type' => 'application/json; charset=utf-8', 'X-Request-Id' => is_string($requestId) ? $requestId : ''],
            (string) json_encode($outcome['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }
}
