<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Infra\Db\OpenPlatformStore;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Module\OpenPlatform\ApiKeyService;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgSql;
use support\Request;
use support\Response;
use Throwable;

/** 开放平台密钥与 Webhook 投递的运维接口。 */
final class OpenPlatformOpsController
{
    private readonly RequestContextStore $contexts;

    public function __construct(?RequestContextStore $contexts = null)
    {
        $this->contexts = $contexts ?? new RequestContextStore();
    }

    public function apiKeys(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $this->requirePermission($kernel, $request, 'ops:open-platform:index');
            [$page, $pageSize] = $this->pageQuery($request);
            $orgKey = $this->orgKey();
            $total = OrgSql::int($kernel->connection->fetchOne(
                'SELECT COUNT(*) FROM sand_open_api_key WHERE org_key = ? AND delete_time IS NULL',
                [$orgKey],
            ));
            $rows = $kernel->connection->fetchAllAssociative(
                'SELECT id, prefix, name, scopes_json, status, previous_secret_hash, expire_time, revoke_time, create_time, last_used_time FROM sand_open_api_key WHERE org_key = ? AND delete_time IS NULL ORDER BY create_time DESC, id DESC LIMIT ? OFFSET ?',
                [$orgKey, $pageSize, ($page - 1) * $pageSize],
            );
            $items = [];
            foreach ($rows as $row) {
                $items[] = $this->keyItem($row);
            }

            return ApiOutcome::ok(['items' => $items, 'total' => $total, 'page' => $page, 'page_size' => $pageSize], $requestId);
        });
    }

    public function issueApiKey(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $this->requirePermission($kernel, $request, 'ops:open-platform:issue');
            $body = RequestBody::parse($request);
            $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
            $rawScopes = $body['scopes'] ?? [];
            if ($name === '' || mb_strlen($name) > 64 || !is_array($rawScopes)) {
                throw OrgException::invalid(['name' => [ErrorText::detail('field_invalid')]]);
            }
            $scopes = [];
            foreach ($rawScopes as $scope) {
                if (!is_string($scope) || trim($scope) === '' || strlen($scope) > 128 || preg_match('/\s/', $scope) === 1) {
                    throw OrgException::invalid(['scopes' => [ErrorText::detail('field_invalid')]]);
                }
                if (!in_array($scope, $scopes, true)) {
                    $scopes[] = $scope;
                }
            }
            if ($scopes === []) {
                throw OrgException::invalid(['scopes' => [ErrorText::detail('field_required')]]);
            }
            $expire = null;
            $rawExpire = $body['expire_time'] ?? null;
            if (is_string($rawExpire) && trim($rawExpire) !== '') {
                try {
                    $expire = new \DateTimeImmutable($rawExpire);
                } catch (\Exception) {
                    throw OrgException::invalid(['expire_time' => [ErrorText::detail('time_format_invalid')]]);
                }
            }
            $orgKey = $this->orgKey();
            $issued = $this->service($kernel)->issue($orgKey, $scopes, $expire);
            $kernel->connection->executeStatement(
                'UPDATE sand_open_api_key SET name = ? WHERE id = ? AND org_key = ?',
                [$name, $issued->key->id, $orgKey],
            );
            $row = $kernel->connection->fetchAssociative(
                'SELECT id, prefix, name, scopes_json, status, previous_secret_hash, expire_time, revoke_time, create_time, last_used_time FROM sand_open_api_key WHERE id = ? AND org_key = ?',
                [$issued->key->id, $orgKey],
            );

            return ApiOutcome::ok(['key' => is_array($row) ? $this->keyItem($row) : null, 'secret' => $issued->secret], $requestId);
        });
    }

    public function rotateApiKey(Request $request, string $key_id): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId) use ($key_id): array {
            $this->requirePermission($kernel, $request, 'ops:open-platform:rotate');
            [$store, $service, $key] = $this->keyForWrite($kernel, $key_id);
            $issued = $service->rotate($key);
            $row = $kernel->connection->fetchAssociative(
                'SELECT id, prefix, name, scopes_json, status, previous_secret_hash, expire_time, revoke_time, create_time, last_used_time FROM sand_open_api_key WHERE id = ? AND org_key = ?',
                [$key->id, $this->orgKey()],
            );

            return ApiOutcome::ok(['key' => is_array($row) ? $this->keyItem($row) : null, 'secret' => $issued->secret], $requestId);
        });
    }

    public function revokeApiKey(Request $request, string $key_id): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId) use ($key_id): array {
            $this->requirePermission($kernel, $request, 'ops:open-platform:revoke');
            [, $service, $key] = $this->keyForWrite($kernel, $key_id);
            $service->revoke($key, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

            return ApiOutcome::ok([], $requestId);
        });
    }

    public function webhookDeliveries(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $this->requirePermission($kernel, $request, 'ops:open-platform:index');
            [$page, $pageSize] = $this->pageQuery($request);
            $orgKey = $this->orgKey();
            $where = ' WHERE d.org_key = ?';
            $params = [$orgKey];
            $state = $request->get('state');
            if (is_string($state) && $state !== '') {
                $mapped = ['queued' => 'pending', 'delivering' => 'pending', 'succeeded' => 'succeeded', 'failed' => 'failed', 'blocked' => 'cancelled'][$state] ?? null;
                if ($mapped !== null) {
                    $where .= ' AND d.state = ?';
                    $params[] = $mapped;
                }
            }
            $total = OrgSql::int($kernel->connection->fetchOne('SELECT COUNT(*) FROM sand_open_webhook_delivery d' . $where, $params));
            $rows = $kernel->connection->fetchAllAssociative(
                'SELECT d.id, d.subscription_id, d.topic, d.state, d.response_status, d.attempt_count, d.error, d.create_time, d.update_time, s.target_url FROM sand_open_webhook_delivery d LEFT JOIN sand_open_webhook_subscription s ON s.id = d.subscription_id' . $where . ' ORDER BY d.create_time DESC, d.id DESC LIMIT ? OFFSET ?',
                array_merge($params, [$pageSize, ($page - 1) * $pageSize]),
            );
            $items = [];
            foreach ($rows as $row) {
                $rawState = OrgSql::str($row['state'] ?? null);
                $state = match ($rawState) {
                    'succeeded' => 'succeeded',
                    'failed' => 'failed',
                    'cancelled' => 'blocked',
                    default => 'queued',
                };
                $terminal = in_array($rawState, ['succeeded', 'failed', 'cancelled'], true);
                $items[] = [
                    'id' => (string) OrgSql::int($row['id'] ?? null),
                    'subscription_id' => (string) OrgSql::int($row['subscription_id'] ?? null),
                    'topic' => OrgSql::str($row['topic'] ?? null),
                    'target_url' => OrgSql::str($row['target_url'] ?? null),
                    'state' => $state,
                    'response_status' => is_numeric($row['response_status'] ?? null) ? (int) $row['response_status'] : null,
                    'attempt' => OrgSql::int($row['attempt_count'] ?? null),
                    'error_message' => is_string($row['error'] ?? null) ? $row['error'] : null,
                    'create_time' => OrgSql::time($row['create_time'] ?? null),
                    'finish_time' => $terminal ? OrgSql::time($row['update_time'] ?? null) : null,
                ];
            }

            return ApiOutcome::ok(['items' => $items, 'total' => $total, 'page' => $page, 'page_size' => $pageSize], $requestId);
        });
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function keyItem(array $row): array
    {
        $status = OrgSql::int($row['status'] ?? null);
        $rotating = is_string($row['previous_secret_hash'] ?? null) && $row['previous_secret_hash'] !== '';

        return [
            'id' => (string) OrgSql::int($row['id'] ?? null),
            'key_id' => OrgSql::str($row['prefix'] ?? null),
            'name' => OrgSql::str($row['name'] ?? null),
            'scopes' => $this->stringList($row['scopes_json'] ?? null),
            'state' => $status === 2 ? 'revoked' : ($rotating ? 'rotating' : 'active'),
            'create_time' => OrgSql::time($row['create_time'] ?? null),
            'expire_time' => OrgSql::time($row['expire_time'] ?? null),
            'last_used_time' => OrgSql::time($row['last_used_time'] ?? null),
        ];
    }

    /** @return array{OpenPlatformStore, ApiKeyService, \Sandadmin\Module\OpenPlatform\ApiKey} */
    private function keyForWrite(BizKernel $kernel, string $keyId): array
    {
        if (preg_match('/^\d+$/', $keyId) !== 1) {
            throw OrgException::invalid(['key_id' => [ErrorText::detail('field_invalid')]]);
        }
        $store = new OpenPlatformStore($kernel->connection);
        $key = $store->findKey($keyId);
        if ($key === null || $key->orgKey !== $this->orgKey()) {
            throw OrgException::roleNotFound();
        }

        return [$store, $this->service($kernel), $key];
    }

    private function service(BizKernel $kernel): ApiKeyService
    {
        return new ApiKeyService(
            new OpenPlatformStore($kernel->connection),
            EnvKeyProvider::fromEnv(),
            static fn (): string => (string) SnowflakeRuntime::next(),
        );
    }

    /** @return list<string> */
    private function stringList(mixed $raw): array
    {
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        $items = [];
        foreach ($decoded as $value) {
            if (is_string($value)) {
                $items[] = $value;
            }
        }

        return $items;
    }

    private function orgKey(): string
    {
        return (new OrgContextStore())->requireCurrent()->org()->shardKey();
    }

    private function actor(BizKernel $kernel, Request $request): OrgActor
    {
        $actor = $kernel->principal->resolve($request);
        if ($actor === null) {
            throw OrgException::unauthenticated();
        }

        return $actor;
    }

    private function requirePermission(BizKernel $kernel, Request $request, string $permission): OrgActor
    {
        $actor = $this->actor($kernel, $request);
        if (!$actor->can($permission)) {
            throw OrgException::denied();
        }

        return $actor;
    }

    /** @return array{int, int} */
    private function pageQuery(Request $request): array
    {
        $page = is_numeric($request->get('page')) ? max(1, (int) $request->get('page')) : 1;
        $size = is_numeric($request->get('page_size')) ? (int) $request->get('page_size') : 20;

        return [$page, min(100, max(1, $size))];
    }

    /** @param \Closure(BizKernel, Request, string): array{status: int, body: array<string, mixed>} $work */
    private function run(Request $request, \Closure $work): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if ($kernel === null) {
                return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId));
            }

            /** @var array{status: int, body: array<string, mixed>} $outcome */
            $outcome = $work->__invoke($kernel, $request, $requestId);

            return $this->send($outcome);
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (Throwable $error) {
            error_log('OpenPlatformOpsController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId));
        }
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
