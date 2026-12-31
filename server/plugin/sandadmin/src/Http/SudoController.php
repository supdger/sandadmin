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
use Sandadmin\Module\Lifecycle\SudoException;
use Sandadmin\Module\Lifecycle\SudoOperation;
use Sandadmin\Module\Lifecycle\SudoScope;
use Sandadmin\Module\Lifecycle\SudoService;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Package\PackageGate;
use Sandadmin\Module\Package\SessionLifecycleAuthorization;
use support\Request;
use support\Response;
use Throwable;

/** 高危操作的一次性二次验证挑战与凭据签发。 */
final class SudoController
{
    private readonly RequestContextStore $contexts;

    public function __construct(?RequestContextStore $contexts = null)
    {
        $this->contexts = $contexts ?? new RequestContextStore();
    }

    public function createChallenge(Request $request): Response
    {
        return $this->run($request, 'challenge');
    }

    public function verify(Request $request): Response
    {
        return $this->run($request, 'verify');
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function challengeOutcome(BizKernel $kernel, OrgActor $actor, Request $request, string $requestId): array
    {
        $denied = $this->guardActor($actor, $request, $requestId);
        if ($denied !== null) {
            return $denied;
        }
        $body = $this->body($request);
        $operationValue = is_string($body['operation'] ?? null) ? trim((string) $body['operation']) : '';
        $operation = SudoOperation::tryFrom($operationValue);
        $pluginCode = is_string($body['plugin_code'] ?? null) ? trim((string) $body['plugin_code']) : '';
        $requestHash = is_string($body['request_hash'] ?? null) ? trim((string) $body['request_hash']) : '';
        $targetVersion = $body['target_version'] ?? null;
        $packageHash = $body['package_sha256'] ?? null;
        $fields = [];
        if ($operation === null) {
            $fields[] = 'operation';
        }
        if (preg_match('/\A[a-z0-9]+(-[a-z0-9]+)*\z/', $pluginCode) !== 1) {
            $fields[] = 'plugin_code';
        }
        if (preg_match('/\A[a-f0-9]{64}\z/', $requestHash) !== 1) {
            $fields[] = 'request_hash';
        }
        if ($targetVersion !== null && (!is_string($targetVersion) || strlen($targetVersion) > 64)) {
            $fields[] = 'target_version';
        }
        if ($packageHash !== null && (!is_string($packageHash) || preg_match('/\A[a-f0-9]{64}\z/', $packageHash) !== 1)) {
            $fields[] = 'package_sha256';
        }
        if ($fields !== []) {
            return $this->validationFailure($fields, $requestId);
        }
        if (!$operation->allowedInCompiled() && !PackageGate::opsEnabled()) {
            return ApiOutcome::fail(403, ErrorCodeRegistry::WEB_CHANNEL_DISABLED, ErrorText::forCode(ErrorCodeRegistry::WEB_CHANNEL_DISABLED), [], $requestId);
        }
        $authorization = $this->authorization($kernel, $actor);
        if ($authorization === null) {
            return ApiOutcome::fail(403, ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN), [], $requestId);
        }
        $scope = new SudoScope(
            $actor->userId,
            (string) $authorization['session_id'],
            $authorization['authz_version'],
            $operation,
            $pluginCode,
            is_string($targetVersion) ? $targetVersion : null,
            is_string($packageHash) ? $packageHash : null,
            $requestHash,
        );

        return ApiOutcome::ok($this->service($kernel)->createChallenge($scope), $requestId);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function verifyOutcome(BizKernel $kernel, OrgActor $actor, Request $request, string $requestId): array
    {
        $denied = $this->guardActor($actor, $request, $requestId);
        if ($denied !== null) {
            return $denied;
        }
        $body = $this->body($request);
        $challengeId = is_string($body['challenge_id'] ?? null) ? trim((string) $body['challenge_id']) : '';
        $method = is_string($body['method'] ?? null) ? trim((string) $body['method']) : '';
        $credential = is_string($body['credential'] ?? null) ? (string) $body['credential'] : '';
        $fields = [];
        if (preg_match('/\Asch_[a-f0-9]{32}\z/', $challengeId) !== 1) {
            $fields[] = 'challenge_id';
        }
        if ($method !== 'password' && $method !== 'totp') {
            $fields[] = 'method';
        }
        if ($credential === '') {
            $fields[] = 'credential';
        }
        if ($fields !== []) {
            return $this->validationFailure($fields, $requestId);
        }
        $authorization = $this->authorization($kernel, $actor);
        if ($authorization === null) {
            return ApiOutcome::fail(403, ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN), [], $requestId);
        }

        /** @var 'password'|'totp' $method */
        return ApiOutcome::ok($this->service($kernel)->verifyChallenge(
            $challengeId,
            $method,
            $credential,
            $actor->userId,
            (string) $authorization['session_id'],
            $authorization['authz_version'],
            ClientIpResolver::clientIp($request),
        ), $requestId);
    }

    /** @return array{status: int, body: array<string, mixed>}|null */
    private function guardActor(OrgActor $actor, Request $request, string $requestId): ?array
    {
        if (!$actor->isSuper) {
            return ApiOutcome::fail(403, ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN), [], $requestId);
        }
        if (!PackageGate::isTrustedNetwork(ClientIpResolver::clientIp($request))) {
            return ApiOutcome::fail(403, ErrorCodeRegistry::NETWORK_BOUNDARY_REJECTED, ErrorText::forCode(ErrorCodeRegistry::NETWORK_BOUNDARY_REJECTED), [], $requestId);
        }

        return null;
    }

    /** @return array{user_id: int, session_id: int, authz_version: int}|null */
    private function authorization(BizKernel $kernel, OrgActor $actor): ?array
    {
        if ($actor->sessionId === null) {
            return null;
        }

        return (new SessionLifecycleAuthorization($kernel->connection))->snapshot($actor->userId, $actor->sessionId);
    }

    /**
     * @param list<string> $fields
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function validationFailure(array $fields, string $requestId): array
    {
        $details = [];
        foreach (array_unique($fields) as $field) {
            $details[$field] = [ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED)];
        }

        return ApiOutcome::fail(422, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), $details, $requestId);
    }

    /**
     * TypePHP 静态可分派要求：不用变量闭包回调，两个动作按显式 match 分支。
     *
     * @param 'challenge'|'verify' $action
     */
    private function run(Request $request, string $action): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if ($kernel === null) {
                return $this->send(ApiOutcome::dependency($requestId));
            }
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                throw OrgException::unauthenticated();
            }
            $outcome = match ($action) {
                'challenge' => $this->challengeOutcome($kernel, $actor, $request, $requestId),
                'verify' => $this->verifyOutcome($kernel, $actor, $request, $requestId),
            };

            return $this->send($outcome);
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (SudoException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), [], $requestId));
        } catch (Throwable $error) {
            error_log('SudoController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::unexpected($error, $requestId));
        }
    }

    private function service(BizKernel $kernel): SudoService
    {
        return new SudoService(
            new DatabaseSudoStore($kernel->connection),
            new DatabaseSudoVerifier($kernel->connection),
        );
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        $posted = $request->post();
        if (is_array($posted) && $posted !== []) {
            return $this->stringKeys($posted);
        }
        $raw = $request->rawBody();
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $this->stringKeys($decoded) : [];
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
