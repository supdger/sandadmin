<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\Security\ClientIpResolver;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Module\Lifecycle\DatabaseSudoStore;
use Sandadmin\Module\Lifecycle\DatabaseSudoVerifier;
use Sandadmin\Module\Lifecycle\SudoService;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Package\PackageOps;
use support\Request;
use support\Response;
use Throwable;
use Webman\Http\UploadFile;

/**
 * 插件安装、升级、启停、卸载与系统升级的网页入口。
 * 网页只做门禁校验与登记 queued 申请单，由独立生命周期执行器完成业务操作。
 */
final class PackageController
{
    private readonly RequestContextStore $contexts;

    private readonly RequestHeaders $headers;

    public function __construct(
        ?RequestContextStore $contexts = null,
        private readonly ?SudoService $sudoService = null,
    ) {
        $this->contexts = $contexts ?? new RequestContextStore();
        $this->headers = new RequestHeaders();
    }

    public function install(Request $request, string $plugin_code): Response
    {
        $body = $this->body($request);
        $targetVersion = is_string($body['target_version'] ?? null) && $body['target_version'] !== '' ? $body['target_version'] : null;

        return $this->runWrite($request, fn (PackageOps $ops, OrgActor $actor, string $requestId, string $clientIp, ?string $sudoToken, string $sessionId, int $authzVersion, ?string $idempotencyKey): array => $ops->install(
            $plugin_code,
            $actor,
            $requestId,
            $clientIp,
            $sudoToken,
            $sessionId,
            $authzVersion,
            $idempotencyKey,
            $targetVersion,
            $body,
        ));
    }

    public function upgrade(Request $request, string $plugin_code): Response
    {
        $body = $this->body($request);
        $targetVersion = is_string($body['target_version'] ?? null) && $body['target_version'] !== '' ? $body['target_version'] : null;

        return $this->runWrite($request, fn (PackageOps $ops, OrgActor $actor, string $requestId, string $clientIp, ?string $sudoToken, string $sessionId, int $authzVersion, ?string $idempotencyKey): array => $ops->upgrade(
            $plugin_code,
            $actor,
            $requestId,
            $clientIp,
            $sudoToken,
            $sessionId,
            $authzVersion,
            $idempotencyKey,
            $targetVersion,
            $body,
        ));
    }

    public function enable(Request $request, string $plugin_code): Response
    {
        $body = $this->body($request);
        $expectedVersion = is_int($body['expected_state_version'] ?? null) ? $body['expected_state_version'] : null;
        $reason = is_string($body['reason'] ?? null) ? $body['reason'] : '';

        return $this->runWrite($request, fn (PackageOps $ops, OrgActor $actor, string $requestId, string $clientIp, ?string $sudoToken, string $sessionId, int $authzVersion, ?string $idempotencyKey): array => $ops->enable(
            $plugin_code,
            $actor,
            $requestId,
            $clientIp,
            $sudoToken,
            $sessionId,
            $authzVersion,
            $idempotencyKey,
            $expectedVersion,
            $reason,
            $body,
        ));
    }

    public function disable(Request $request, string $plugin_code): Response
    {
        $body = $this->body($request);
        $expectedVersion = is_int($body['expected_state_version'] ?? null) ? $body['expected_state_version'] : null;
        $reason = is_string($body['reason'] ?? null) ? $body['reason'] : '';

        return $this->runWrite($request, fn (PackageOps $ops, OrgActor $actor, string $requestId, string $clientIp, ?string $sudoToken, string $sessionId, int $authzVersion, ?string $idempotencyKey): array => $ops->disable(
            $plugin_code,
            $actor,
            $requestId,
            $clientIp,
            $sudoToken,
            $sessionId,
            $authzVersion,
            $idempotencyKey,
            $expectedVersion,
            $reason,
            $body,
        ));
    }

    public function uninstall(Request $request, string $plugin_code): Response
    {
        $body = $this->body($request);
        $rawPurge = $body['purge_data'] ?? false;
        $purge = $rawPurge === true || $rawPurge === 1 || $rawPurge === '1' || $rawPurge === 'true';

        return $this->runWrite($request, fn (PackageOps $ops, OrgActor $actor, string $requestId, string $clientIp, ?string $sudoToken, string $sessionId, int $authzVersion, ?string $idempotencyKey): array => $ops->uninstall(
            $plugin_code,
            $purge,
            $actor,
            $requestId,
            $clientIp,
            $sudoToken,
            $sessionId,
            $authzVersion,
            $idempotencyKey,
            $body,
        ));
    }

    public function upgradeAll(Request $request): Response
    {
        return $this->runWrite($request, fn (PackageOps $ops, OrgActor $actor, string $requestId, string $clientIp, ?string $sudoToken, string $sessionId, int $authzVersion): array => $ops->upgradeAll(
            $actor,
            $requestId,
            $clientIp,
            $sudoToken,
            $sessionId,
            $authzVersion,
        ));
    }

    public function upload(Request $request): Response
    {
        $upload = $request->file('package');
        if (!$upload instanceof UploadFile || !$upload->isValid()) {
            return $this->failEarly($request, 422, ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID));
        }
        $name = $upload->getUploadName();
        $sourcePath = $upload->getPathname();
        $fileName = is_string($name) && $name !== '' ? $name : 'package.zip';
        $body = $this->body($request);
        $pluginCode = is_string($body['plugin_code'] ?? null) ? trim($body['plugin_code']) : '';
        $targetVersion = is_string($body['target_version'] ?? null) && $body['target_version'] !== '' ? $body['target_version'] : null;

        return $this->runWrite($request, fn (PackageOps $ops, OrgActor $actor, string $requestId, string $clientIp, ?string $sudoToken, string $sessionId, int $authzVersion, ?string $idempotencyKey): array => $ops->uploadFile(
            $fileName,
            $sourcePath,
            $pluginCode,
            $actor,
            $requestId,
            $clientIp,
            $sudoToken,
            $sessionId,
            $authzVersion,
            $idempotencyKey,
            $targetVersion,
        ));
    }

    public function show(Request $request, string $plugin_code): Response
    {
        return $this->read($request, fn (PackageOps $ops, string $requestId): array => $ops->showPlugin($plugin_code, $requestId));
    }

    public function startUpdate(Request $request): Response
    {
        return $this->runWrite($request, fn (PackageOps $ops, OrgActor $actor, string $requestId): array => $ops->startUpdate($actor, $requestId));
    }

    /**
     * @param callable(PackageOps, OrgActor, string, string, ?string, string, int, ?string): array{status: int, body: array<string, mixed>} $work
     */
    private function runWrite(Request $request, callable $work): Response
    {
        $context = $this->contexts->ensure($request);
        $requestId = $context->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if ($kernel === null) {
                return $this->send(ApiOutcome::dependency($requestId));
            }
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                throw OrgException::unauthenticated();
            }
            $context = $this->contexts->ensure($request);
            if ($context->user === null || $context->user->sessionId === null || $context->user->sessionId === '') {
                throw OrgException::unauthenticated();
            }
            $authzVersion = $context->user->authzVersion;
            $sessionId = $context->user->sessionId;
            $clientIp = ClientIpResolver::clientIp($request);
            $sudoToken = $this->headers->optional($request, SudoService::HEADER_NAME);
            $idempotencyKey = $this->headers->optional($request, 'Idempotency-Key');
            $sudoService = $this->sudoService ?? new SudoService(
                new DatabaseSudoStore($kernel->connection),
                new DatabaseSudoVerifier($kernel->connection),
            );
            $ops = new PackageOps($kernel->connection, null, null, null, $sudoService);

            return $this->send(($work)($ops, $actor, $requestId, $clientIp, $sudoToken, $sessionId, $authzVersion, $idempotencyKey));
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (Throwable $error) {
            error_log('PackageController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::unexpected($error, $requestId));
        }
    }

    /**
     * @param callable(PackageOps, string): array{status: int, body: array<string, mixed>} $work
     */
    private function read(Request $request, callable $work): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if ($kernel === null) {
                return $this->send(ApiOutcome::dependency($requestId));
            }
            if ($kernel->principal->resolve($request) === null) {
                throw OrgException::unauthenticated();
            }

            return $this->send($work(new PackageOps($kernel->connection), $requestId));
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (Throwable $error) {
            error_log('PackageController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::unexpected($error, $requestId));
        }
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        $post = $request->post();
        if (is_array($post) && $post !== []) {
            $result = [];
            foreach ($post as $key => $value) {
                if (is_string($key)) {
                    $result[$key] = $value;
                }
            }

            return $result;
        }
        $raw = $request->rawBody();
        if (trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $result = [];
                foreach ($decoded as $key => $value) {
                    if (is_string($key)) {
                        $result[$key] = $value;
                    }
                }

                return $result;
            }
        }

        return [];
    }

    private function failEarly(Request $request, int $status, string $code, string $message): Response
    {
        return $this->send(ApiOutcome::fail($status, $code, $message, [], $this->contexts->ensure($request)->requestId));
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
