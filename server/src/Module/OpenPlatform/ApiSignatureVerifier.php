<?php

declare(strict_types=1);

namespace Sandadmin\Module\OpenPlatform;

use Sandadmin\Domain\Crypto\KeyProviderInterface;

/** HMAC-SHA256 请求验签：时间窗、原子 nonce、常量时间比对、密钥双活与吊销。 */
final readonly class ApiSignatureVerifier
{
    /** @var \Closure(): \DateTimeImmutable */
    private \Closure $clock;

    /** @param null|\Closure(): \DateTimeImmutable $clock */
    public function __construct(
        private ApiKeyStore $store,
        private KeyProviderInterface $keys,
        private ReplayCache $replay,
        private int $windowSeconds = 300,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function verify(SignedApiRequest $request, string $requiredScope): ApiIdentity
    {
        $now = ($this->clock)();
        $timestamp = ctype_digit($request->timestamp) ? (int) $request->timestamp : 0;
        if ($timestamp <= 0 || abs($now->getTimestamp() - $timestamp) > $this->windowSeconds) {
            throw new ApiAuthException('请求时间戳已过期', 'timestamp_expired');
        }
        if (strlen($request->nonce) < 16 || strlen($request->nonce) > 128) {
            throw new ApiAuthException('请求随机数不正确', 'nonce_invalid');
        }
        $key = $this->store->findKey($request->keyId);
        if ($key === null || !$key->usable($now)) {
            throw new ApiAuthException('API Key 不存在或已停用', 'key_revoked');
        }
        if (preg_match('/^[0-9a-f]{64}$/', $request->signature) !== 1 || !$this->signatureMatches($key, $request)) {
            throw new ApiAuthException('请求签名不正确', 'signature_invalid');
        }
        if (!$key->allowsScope($requiredScope)) {
            throw new ApiAuthException('API Key 没有这个权限范围', 'scope_denied', 403);
        }
        $digest = hash('sha256', $key->id . '|' . $request->nonce);
        if (!$this->replay->reserve($digest, $this->windowSeconds * 2 + 1, $now)) {
            throw new ApiAuthException('重复请求已被拒绝', 'replay_rejected', 409);
        }
        return new ApiIdentity($key->id, $key->orgKey, $key->scopes);
    }

    private function signatureMatches(ApiKey $key, SignedApiRequest $request): bool
    {
        $base = strtoupper($request->method) . "\n" . $request->path . "\n"
            . hash('sha256', $request->body) . "\n" . $request->timestamp . "\n" . $request->nonce;
        $matched = false;
        foreach ($key->secretBoxes() as $box) {
            $secret = $this->keys->unwrapKey($box, $key->orgKey);
            $expected = hash_hmac('sha256', $base, $secret);
            $matched = hash_equals($expected, strtolower($request->signature)) || $matched;
        }
        return $matched;
    }

    public static function sign(string $secret, string $method, string $path, string $body, string $timestamp, string $nonce): string
    {
        $base = strtoupper($method) . "\n" . $path . "\n" . hash('sha256', $body) . "\n" . $timestamp . "\n" . $nonce;
        return hash_hmac('sha256', $base, $secret);
    }
}
