<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\SandIam;

use Sandadmin\Application\Error\ErrorText;

/**
 * SandIAM Access Token 签发与校验。iss/aud/typ 三项固定独立，
 * 平台后台令牌即使同为 JWT 也不会通过这道边界。
 */
final class AccessTokenIssuer
{
    public function __construct(
        private readonly SandIamConfig $config,
        private readonly SigningKeyService $signingKeys,
    ) {
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $application
     * @param array<string, mixed> $family
     * @return array{access_token:string,token_type:string,expires_in:int}
     */
    public function issue(array $user, array $application, array $family, string $scope, int $ttlSeconds): array
    {
        $material = $this->signingKeys->activeMaterial();
        $now = time();
        $claims = [
            'iss' => $this->config->issuer,
            'aud' => $this->config->audience,
            'typ' => 'iam_access',
            'sub' => (string) IamSql::int($user['id'] ?? null),
            'tenant_id' => (string) IamSql::int($user['tenant_id'] ?? null),
            'application_id' => (string) IamSql::int($application['id'] ?? null),
            'client_id' => IamSql::str($application['client_id'] ?? null),
            'family_id' => (string) IamSql::int($family['id'] ?? null),
            'authz_version' => IamSql::int($user['authz_version'] ?? 1),
            'scope' => $scope,
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + $ttlSeconds,
            'jti' => bin2hex(random_bytes(16)),
        ];

        return [
            'access_token' => Rs256Jwt::encode($claims, $material['private_pem'], $material['kid']),
            'token_type' => 'Bearer',
            'expires_in' => $ttlSeconds,
        ];
    }

    /**
     * OIDC ID Token；audience 按 OIDC 规则取 client_id，与 SandIAM 资源访问令牌 audience 分开。
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $application
     */
    public function issueId(array $user, array $application, int $authTime, int $ttlSeconds, ?string $nonce): string
    {
        $material = $this->signingKeys->activeMaterial();
        $now = time();
        $claims = [
            'iss' => $this->config->issuer,
            'aud' => IamSql::str($application['client_id'] ?? null),
            'typ' => 'iam_id',
            'sub' => (string) IamSql::int($user['id'] ?? null),
            'auth_time' => $authTime,
            'iat' => $now,
            'exp' => $now + $ttlSeconds,
        ];
        if ($nonce !== null && $nonce !== '') {
            $claims['nonce'] = $nonce;
        }

        return Rs256Jwt::encode($claims, $material['private_pem'], $material['kid']);
    }

    /** @return array<string, mixed> */
    public function verify(string $token): array
    {
        $kid = Rs256Jwt::kidOf($token);
        if ($kid === null) {
            throw SandIamException::unauthorized(ErrorText::detail('iam_token_type_invalid'));
        }
        $material = $this->signingKeys->materialForKid($kid);
        if ($material === null) {
            throw SandIamException::unauthorized(ErrorText::detail('iam_token_signature_invalid'));
        }
        $claims = Rs256Jwt::decodeVerified($token, $material['public_pem'], $material['kid']);
        if (($claims['iss'] ?? null) !== $this->config->issuer
            || ($claims['aud'] ?? null) !== $this->config->audience
            || (($claims['typ'] ?? null) !== 'iam_access')
        ) {
            throw SandIamException::unauthorized(ErrorText::detail('iam_token_type_invalid'));
        }
        $expires = $claims['exp'] ?? null;
        $notBefore = $claims['nbf'] ?? 0;
        if (!is_int($expires) || $expires <= time() || !is_int($notBefore) || $notBefore > time()) {
            throw SandIamException::unauthorized(ErrorText::detail('iam_token_expired'));
        }
        foreach (['sub', 'tenant_id', 'application_id', 'family_id'] as $claim) {
            if (!is_string($claims[$claim] ?? null) || (string) $claims[$claim] === '') {
                throw SandIamException::unauthorized(ErrorText::detail('iam_token_missing_claims'));
            }
        }

        return $claims;
    }
}
