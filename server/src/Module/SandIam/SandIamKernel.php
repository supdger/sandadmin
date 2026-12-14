<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\SandIam;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Crypto\KeyProviderInterface;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;

/** SandIAM 一次请求内的服务装配；不放请求态，不碰平台后台身份链。 */
final readonly class SandIamKernel
{
    public function __construct(
        public SandIamStore $store,
        public PasswordUserService $users,
        public OAuthService $oauth,
        public PortalSessionService $portalSessions,
        public ClientAdminService $clients,
        public SigningKeyService $signingKeys,
        public SandIamConfig $config,
    ) {
    }

    public static function fromConnection(
        Connection $connection,
        ?KeyProviderInterface $keyProvider = null,
        ?SandIamConfig $config = null,
    ): self {
        $config ??= SandIamConfig::fromEnv();
        $store = new SandIamStore($connection);
        $signingKeys = new SigningKeyService($store, $keyProvider ?? EnvKeyProvider::fromEnv());
        $tokens = new AccessTokenIssuer($config, $signingKeys);
        $users = new PasswordUserService($store, $tokens, PasswordResetMailer::fromEnv());

        return new self(
            $store,
            $users,
            new OAuthService($store, $users, $tokens, $config),
            new PortalSessionService($store, $users),
            new ClientAdminService($store, $users),
            $signingKeys,
            $config,
        );
    }

    public static function fromWebman(): ?self
    {
        if (!function_exists('config')) {
            return null;
        }
        try {
            $registry = ConnectionRegistry::fromWebman();
            if (!$registry instanceof ConnectionRegistry) {
                return null;
            }

            return self::fromConnection($registry->host());
        } catch (\Throwable $error) {
            error_log('SandIAM 初始化失败 ' . $error::class . ': ' . $error->getMessage());

            return null;
        }
    }
}
