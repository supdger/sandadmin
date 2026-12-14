<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\SandIam;

use Sandadmin\Application\Error\ErrorText;

/** SandIAM scope 白名单、客户端授权范围与资源端操作范围的唯一判定口。 */
final class ScopePolicy
{
    public const OPENID = 'openid';
    public const PROFILE = 'profile';
    public const EMAIL = 'email';
    public const PHONE = 'phone';
    public const USER_WRITE = 'iam:user:write';
    public const USER_FREEZE = 'iam:user:freeze';
    public const CLIENT_WRITE = 'iam:client:write';

    /** @var list<string> */
    public const SUPPORTED_SCOPES = [
        self::OPENID,
        self::PROFILE,
        self::EMAIL,
        self::PHONE,
        self::USER_WRITE,
        self::USER_FREEZE,
        self::CLIENT_WRITE,
    ];

    /** @var list<string> */
    public const OIDC_SCOPES = [
        self::OPENID,
        self::PROFILE,
        self::EMAIL,
        self::PHONE,
    ];

    /** @var list<string> */
    public const FIRST_PARTY_SCOPES = self::SUPPORTED_SCOPES;

    /** @return list<string> */
    public static function parse(string $scope): array
    {
        $trimmed = trim($scope);
        $parts = $trimmed === '' ? [] : preg_split('/\s+/', $trimmed);
        if ($parts === false || $parts === []) {
            throw SandIamException::invalidScope(ErrorText::detail('iam_scope_invalid'));
        }
        $scopes = [];
        foreach ($parts as $part) {
            if (preg_match('/\A[A-Za-z0-9:_.-]+\z/', $part) !== 1) {
                throw SandIamException::invalidScope(ErrorText::detail('iam_scope_invalid'));
            }
            if (!in_array($part, self::SUPPORTED_SCOPES, true)) {
                throw SandIamException::invalidScope(ErrorText::detail('iam_scope_not_whitelisted'));
            }
            if (!in_array($part, $scopes, true)) {
                $scopes[] = $part;
            }
        }

        return $scopes;
    }

    /**
     * @param list<string> $scopes
     * @return list<string>
     */
    public static function normalize(array $scopes): array
    {
        if ($scopes === []) {
            throw SandIamException::invalidScope(ErrorText::detail('iam_scope_required'));
        }
        $normalized = [];
        foreach ($scopes as $scope) {
            if (!in_array($scope, self::SUPPORTED_SCOPES, true)) {
                throw SandIamException::invalidScope(ErrorText::detail('iam_scope_not_whitelisted'));
            }
            if (!in_array($scope, $normalized, true)) {
                $normalized[] = $scope;
            }
        }

        return $normalized;
    }

    /**
     * @param array<string,mixed> $application
     * @return list<string>
     */
    public static function applicationScopes(array $application): array
    {
        $raw = $application['allowed_scopes'] ?? null;
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
        } elseif (is_array($raw)) {
            $decoded = $raw;
        } else {
            throw SandIamException::invalidClient();
        }
        if (!is_array($decoded)) {
            throw SandIamException::invalidClient();
        }
        $scopes = [];
        foreach ($decoded as $scope) {
            if (!is_string($scope)) {
                throw SandIamException::invalidClient();
            }
            $scopes[] = $scope;
        }
        try {
            return self::normalize($scopes);
        } catch (SandIamException) {
            throw SandIamException::invalidClient();
        }
    }

    /**
     * @param list<string> $requested
     * @param list<string> $allowed
     */
    public static function assertAllowed(array $requested, array $allowed): void
    {
        foreach ($requested as $scope) {
            if (!in_array($scope, $allowed, true)) {
                throw SandIamException::invalidScope(ErrorText::detail('iam_scope_not_granted'));
            }
        }
    }

    /** @param list<string> $scopes */
    public static function format(array $scopes): string
    {
        return implode(' ', $scopes);
    }

    /**
     * @param array<string,mixed> $claims
     * @return list<string>
     */
    public static function claimScopes(array $claims): array
    {
        $scope = $claims['scope'] ?? null;
        if (!is_string($scope) || trim($scope) === '') {
            return [];
        }
        try {
            return self::parse($scope);
        } catch (SandIamException) {
            return [];
        }
    }

    /** @param array<string,mixed> $claims */
    public static function has(array $claims, string $required): bool
    {
        return in_array($required, self::claimScopes($claims), true);
    }

    /** @param array<string,mixed> $claims */
    public static function assertClaim(array $claims, string $required): void
    {
        if (!self::has($claims, $required)) {
            throw SandIamException::insufficientScope(ErrorText::detail('iam_scope_insufficient'));
        }
    }
}
