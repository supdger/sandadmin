<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\Security\ClientIpResolver;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Module\Lifecycle\DatabaseSudoStore;
use Sandadmin\Module\Lifecycle\DatabaseSudoVerifier;
use Sandadmin\Module\Lifecycle\SudoException;
use Sandadmin\Module\Lifecycle\SudoOperation;
use Sandadmin\Module\Lifecycle\SudoScope;
use Sandadmin\Module\Lifecycle\SudoService;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Package\PackageGate;
use support\Request;
use support\Response;
use Throwable;

/**
 * 操作级二次验证（sudo）端点：
 * - POST /api/admin/v1/security/sudo/challenges
 * - POST /api/admin/v1/security/sudo/verify
 */
final class SudoController
{
    private const PLUGIN_CODE_PATTERN = '/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/';

    private const SHA256_PATTERN = '/\A[a-f0-9]{64}\z/';

    private readonly RequestContextStore $contexts;

    public function __construct(
        ?RequestContextStore $contexts = null,
        private readonly ?SudoService $sudoService = null,
        private readonly ?string $buildManifest = null,
        /** @var list<string>|null */
        private readonly ?array $trustedCidrs = null,
    ) {
        $this->contexts = $contexts ?? new RequestContextStore();
    }

    public function createChallenge(Request $request): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $resolved = $this->resolveSubject($request);
            if ($resolved === null) {
                return $this->send(ApiOutcome::dependency($requestId));
            }
            [$actor, $sessionId, $authzVersion, $service] = $resolved;
            if (!$actor->isSuper) {
                return $this->send(ApiOutcome::fail(403, ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN), [], $requestId));
            }
            $clientIp = ClientIpResolver::clientIp($request);
            if (!PackageGate::isTrustedNetwork($clientIp, $this->trustedCidrs)) {
                return $this->send(ApiOutcome::fail(403, ErrorCodeRegistry::NETWORK_BOUNDARY_REJECTED, ErrorText::forCode(ErrorCodeRegistry::NETWORK_BOUNDARY_REJECTED), [], $requestId));
            }

            $body = $this->jsonBody($request);
            $rawOp = is_string($body['operation'] ?? null) ? $body['operation'] : '';
            $operation = SudoOperation::tryFrom($rawOp);
            $pluginCode = is_string($body['plugin_code'] ?? null) ? $body['plugin_code'] : '';
            $requestHash = is_string($body['request_hash'] ?? null) ? $body['request_hash'] : '';
            $targetVersion = is_string($body['target_version'] ?? null) && $body['target_version'] !== '' ? $body['target_version'] : null;
            $packageHash = is_string($body['package_sha256'] ?? null) && $body['package_sha256'] !== '' ? $body['package_sha256'] : null;

            if ($operation === null
                || ($pluginCode !== '*' && preg_match(self::PLUGIN_CODE_PATTERN, $pluginCode) !== 1)
                || preg_match(self::SHA256_PATTERN, $requestHash) !== 1
                || ($packageHash !== null && preg_match(self::SHA256_PATTERN, $packageHash) !== 1)
            ) {
                return $this->send(ApiOutcome::fail(422, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), [], $requestId));
            }

            if (PackageGate::compiled($this->buildManifest) && !$operation->allowedInCompiled()) {
                return $this->send(ApiOutcome::fail(404, ErrorCodeRegistry::NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::NOT_FOUND), [], $requestId));
            }
            if (!$operation->allowedInCompiled() && !PackageGate::opsEnabled($this->buildManifest)) {
                return $this->send(ApiOutcome::fail(403, ErrorCodeRegistry::WEB_CHANNEL_DISABLED, ErrorText::forCode(ErrorCodeRegistry::WEB_CHANNEL_DISABLED), [], $requestId));
            }

            $scope = new SudoScope(
                userId: $actor->userId,
                sessionId: $sessionId,
                authzVersion: $authzVersion,
                operation: $operation,
                pluginCode: $pluginCode,
                targetVersion: $targetVersion,
                packageHash: $packageHash,
                requestHash: $requestHash,
            );

            return $this->send(ApiOutcome::ok($service->createChallenge($scope), $requestId));
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (SudoException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), [], $requestId));
        } catch (Throwable $error) {
            error_log('SudoController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::unexpected($error, $requestId));
        }
    }

    public function verifyChallenge(Request $request): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $resolved = $this->resolveSubject($request);
            if ($resolved === null) {
                return $this->send(ApiOutcome::dependency($requestId));
            }
            [$actor, $sessionId, $authzVersion, $service] = $resolved;
            if (!$actor->isSuper) {
                return $this->send(ApiOutcome::fail(403, ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN), [], $requestId));
            }
            $clientIp = ClientIpResolver::clientIp($request);
            if (!PackageGate::isTrustedNetwork($clientIp, $this->trustedCidrs)) {
                return $this->send(ApiOutcome::fail(403, ErrorCodeRegistry::NETWORK_BOUNDARY_REJECTED, ErrorText::forCode(ErrorCodeRegistry::NETWORK_BOUNDARY_REJECTED), [], $requestId));
            }

            $body = $this->jsonBody($request);
            $challengeId = is_string($body['challenge_id'] ?? null) ? trim($body['challenge_id']) : '';
            $method = is_string($body['method'] ?? null) ? $body['method'] : '';
            $credential = is_string($body['credential'] ?? null) ? $body['credential'] : '';

            if ($challengeId === '' || ($method !== 'password' && $method !== 'totp') || $credential === '') {
                return $this->send(ApiOutcome::fail(422, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), [], $requestId));
            }

            $approval = $service->verifyChallenge(
                $challengeId,
                $method,
                $credential,
                $actor->userId,
                $sessionId,
                $authzVersion,
            );

            return $this->send(ApiOutcome::ok($approval, $requestId));
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (SudoException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), [], $requestId));
        } catch (Throwable $error) {
            error_log('SudoController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::unexpected($error, $requestId));
        }
    }

    /**
     * @return array{0: OrgActor, 1: string, 2: int, 3: SudoService}|null
     */
    private function resolveSubject(Request $request): ?array
    {
        $kernel = BizKernel::fromWebman();
        if ($kernel === null) {
            return null;
        }
        $actor = $kernel->principal->resolve($request);
        if ($actor === null) {
            throw OrgException::unauthenticated();
        }
        $context = $this->contexts->ensure($request);
        $authzVersion = $context->user !== null ? $context->user->authzVersion : 1;
        $rawCookie = $request->cookie(SessionCookie::NAME);
        $sessionId = is_string($rawCookie) && $rawCookie !== ''
            ? hash('sha256', $rawCookie)
            : 'user:' . $actor->userId;
        $service = $this->sudoService ?? new SudoService(
            new DatabaseSudoStore($kernel->connection),
            new DatabaseSudoVerifier($kernel->connection),
        );

        return [$actor, $sessionId, $authzVersion, $service];
    }

    /** @return array<string, mixed> */
    private function jsonBody(Request $request): array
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
