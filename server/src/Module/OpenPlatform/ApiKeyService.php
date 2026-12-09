<?php

declare(strict_types=1);

namespace Sandadmin\Module\OpenPlatform;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\Crypto\KeyProviderInterface;

/** API Key 签发、双活轮换与即时吊销。明文只返回一次；库里只留前缀、摘要与主密钥包裹密文。 */
final readonly class ApiKeyService
{
    /** @param \Closure(): string $idGen */
    public function __construct(
        private ApiKeyStore $store,
        private KeyProviderInterface $keys,
        private \Closure $idGen,
    ) {
    }

    /** @param list<string> $scopes */
    public function issue(string $orgKey, array $scopes, ?\DateTimeImmutable $expireTime = null): IssuedApiKey
    {
        if (preg_match('/^[a-z0-9][a-z0-9_.-]{0,63}$/', $orgKey) !== 1 || $scopes === []) {
            throw new \InvalidArgumentException(ErrorText::detail('org_key_or_scopes_invalid'));
        }
        foreach ($scopes as $scope) {
            if (strlen($scope) < 1 || strlen($scope) > 128 || preg_match('/\s/', $scope) === 1) {
                throw new \InvalidArgumentException(ErrorText::detail('scope_format_invalid'));
            }
        }
        $secret = self::mintSecret();
        $key = new ApiKey(
            id: ($this->idGen)(),
            orgKey: $orgKey,
            prefix: 'sak_' . substr(hash('sha256', $secret), 0, 8),
            secretHash: hash('sha256', $secret),
            secretBox: $this->keys->wrapKey($secret, $orgKey),
            previousSecretHash: null,
            previousSecretBox: null,
            scopes: array_values(array_unique($scopes)),
            status: 1,
            expireTime: $expireTime,
            revokeTime: null,
        );
        $this->store->saveKey($key);
        return new IssuedApiKey($key, $secret);
    }

    /** 轮换后新旧两份密钥同时可用；吊销旧副本由 retirePrevious 显式完成。 */
    public function rotate(ApiKey $key): IssuedApiKey
    {
        if ($key->previousSecretBox !== null) {
            throw new \InvalidArgumentException(ErrorText::detail('dual_active_keys_exist'));
        }
        $secret = self::mintSecret();
        $next = new ApiKey(
            id: $key->id,
            orgKey: $key->orgKey,
            prefix: 'sak_' . substr(hash('sha256', $secret), 0, 8),
            secretHash: hash('sha256', $secret),
            secretBox: $this->keys->wrapKey($secret, $key->orgKey),
            previousSecretHash: $key->secretHash,
            previousSecretBox: $key->secretBox,
            scopes: $key->scopes,
            status: 1,
            expireTime: $key->expireTime,
            revokeTime: null,
        );
        $this->saveChange($key, $next);
        return new IssuedApiKey($next, $secret);
    }

    /** 双活窗口收口：旧密钥立即失效，当前密钥继续可用。 */
    public function retirePrevious(ApiKey $key): ApiKey
    {
        $next = new ApiKey($key->id, $key->orgKey, $key->prefix, $key->secretHash, $key->secretBox, null, null, $key->scopes, 1, $key->expireTime, null);
        $this->saveChange($key, $next);
        return $next;
    }

    public function revoke(ApiKey $key, \DateTimeImmutable $now): ApiKey
    {
        $next = new ApiKey($key->id, $key->orgKey, $key->prefix, $key->secretHash, $key->secretBox, $key->previousSecretHash, $key->previousSecretBox, $key->scopes, 2, $key->expireTime, $now);
        $this->saveChange($key, $next);
        return $next;
    }

    private function saveChange(ApiKey $expected, ApiKey $next): void
    {
        if (!$this->store->saveActiveKeyChange($expected, $next)) {
            throw new \RuntimeException(ErrorText::detail('api_key_concurrent_change'));
        }
    }

    private static function mintSecret(): string
    {
        return 'sks_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
