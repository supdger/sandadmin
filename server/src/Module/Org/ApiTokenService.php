<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Org;

use Sandadmin\Application\Error\ErrorText;
use Doctrine\DBAL\Connection;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Infra\Db\SqlDialect;

/** 机器令牌签发：权限码不得超过签发账号当前角色权限，凭证版本与用户行锁内读取值同源。 */
final readonly class ApiTokenService
{
    private const PERMISSION_PATTERN = '/^[a-z0-9][a-z0-9_.:-]{1,95}$/';
    private const SCOPE_PATTERN = '/^[a-z][a-z0-9_-]*(?::[a-z][a-z0-9_-]*)*$/';

    public function __construct(private Connection $connection)
    {
    }

    /**
     * @param list<mixed> $scopes
     * @param list<mixed> $permissionCodes
     */
    public function issue(
        int $userId,
        string $name,
        array $scopes,
        array $permissionCodes,
        int $expireDays,
    ): IssuedApiToken {
        if ($userId <= 0) {
            throw OrgException::invalid(['user_id' => [ErrorText::detail('api_token_user_invalid')]]);
        }
        if (mb_strlen(trim($name)) < 1 || mb_strlen($name) > 64) {
            throw OrgException::invalid(['name' => [ErrorText::detail('api_token_name_invalid')]]);
        }
        if ($expireDays < 1 || $expireDays > 365) {
            throw OrgException::invalid(['expire_days' => [ErrorText::detail('api_token_expire_days_invalid')]]);
        }
        $scopes = $this->validScopes($scopes);
        $permissionCodes = $this->validPermissions($permissionCodes);

        return $this->connection->transactional(function () use ($userId, $name, $scopes, $permissionCodes, $expireDays): IssuedApiToken {
            $this->lockRoles();
            $user = $this->connection->fetchAssociative(
                'SELECT id, authz_version, is_super, status FROM sand_system_user'
                . ' WHERE id = ? AND delete_time IS NULL FOR UPDATE',
                [$userId],
            );
            if (!is_array($user) || OrgSql::int($user['status'] ?? 2) !== 1) {
                throw OrgException::userNotFound();
            }
            $version = OrgSql::int($user['authz_version'] ?? null);
            if ($version <= 0) {
                throw OrgException::invalid(['user_id' => [ErrorText::detail('authz_version_missing')]]);
            }
            $isSuper = ($user['is_super'] ?? false) === true || OrgSql::int($user['is_super'] ?? null) === 1;
            $this->assertPermissionSubset($userId, $permissionCodes, $isSuper);

            $token = bin2hex(random_bytes(32));
            $expires = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify('+' . $expireDays . ' days');
            $dialect = SqlDialect::fromConnection($this->connection);
            $this->connection->executeStatement(
                'INSERT INTO sand_system_api_token (user_id, token_hash, name, scopes, permissions, credential_version, expire_time)'
                . ' VALUES (:user_id, :token_hash, :name, ' . $dialect->jsonParameter(':scopes')
                . ', ' . $dialect->jsonParameter(':permissions') . ', :credential_version, :expire_time)',
                [
                    'user_id' => $userId,
                    'token_hash' => hash('sha256', $token),
                    'name' => trim($name),
                    'scopes' => json_encode($scopes, JSON_THROW_ON_ERROR),
                    'permissions' => json_encode($permissionCodes, JSON_THROW_ON_ERROR),
                    'credential_version' => $version,
                    'expire_time' => $dialect->formatTime($expires),
                ],
            );

            return new IssuedApiToken((int) $this->connection->lastInsertId(), $token);
        });
    }

    /** 与角色授权写共用角色行串行点，签发读取的权限集不能在入库前被并发收窄。 */
    private function lockRoles(): void
    {
        $forUpdate = stripos($this->connection->getDriver()::class, 'sqlite') === false ? ' FOR UPDATE' : '';
        $this->connection->fetchFirstColumn('SELECT id FROM sand_system_role ORDER BY id' . $forUpdate);
    }

    /**
     * @param list<mixed> $scopes
     * @return list<string>
     */
    private function validScopes(array $scopes): array
    {
        if ($scopes === [] || count($scopes) > 16) {
            throw OrgException::invalid(['scopes' => [ErrorText::detail('api_token_scopes_invalid')]]);
        }
        $result = [];
        foreach ($scopes as $scope) {
            if (!is_string($scope) || preg_match(self::SCOPE_PATTERN, $scope) !== 1 || strlen($scope) > 64) {
                throw OrgException::invalid(['scopes' => [ErrorText::detail('api_token_scope_invalid')]]);
            }
            if (!in_array($scope, $result, true)) {
                $result[] = $scope;
            }
        }

        return $result;
    }

    /**
     * @param list<mixed> $permissionCodes
     * @return list<string>
     */
    private function validPermissions(array $permissionCodes): array
    {
        if (count($permissionCodes) > 256) {
            throw OrgException::invalid(['permissions' => [ErrorText::detail('api_token_permissions_too_many')]]);
        }
        $result = [];
        foreach ($permissionCodes as $code) {
            if (!is_string($code) || preg_match(self::PERMISSION_PATTERN, $code) !== 1) {
                throw OrgException::invalid(['permissions' => [ErrorText::detail('api_token_permission_invalid')]]);
            }
            if (!in_array($code, $result, true)) {
                $result[] = $code;
            }
        }
        if (!PermissionRegistry::allDeclared($result)) {
            throw OrgException::invalid(['permissions' => [ErrorText::detail('api_token_permission_missing')]]);
        }

        return $result;
    }

    /** @param list<string> $permissionCodes */
    private function assertPermissionSubset(int $userId, array $permissionCodes, bool $isSuper): void
    {
        if ($permissionCodes === [] || $isSuper) {
            return;
        }
        $rows = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT rp.permission_code FROM sand_system_user_role ur'
            . ' JOIN sand_system_role r ON r.id = ur.role_id AND r.status = 1'
            . ' JOIN sand_system_role_permission rp ON rp.role_id = r.id'
            . ' WHERE ur.user_id = ?',
            [$userId],
        );
        $held = [];
        foreach ($rows as $code) {
            if (is_string($code)) {
                $held[$code] = true;
            }
        }
        foreach ($permissionCodes as $code) {
            if (!isset($held[$code])) {
                throw OrgException::invalid(['permissions' => [ErrorText::detail('api_token_permission_exceeded')]]);
            }
        }
    }
}
