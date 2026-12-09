<?php

declare(strict_types=1);

namespace Sandadmin\Tests\Unit\Module\OpenPlatform;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\OpenPlatform\ApiAuthException;
use Sandadmin\Module\OpenPlatform\ApiKeyService;
use Sandadmin\Module\OpenPlatform\ApiSignatureVerifier;
use Sandadmin\Module\OpenPlatform\MemoryReplayCache;
use Sandadmin\Module\OpenPlatform\SignedApiRequest;
use Sandadmin\Tests\Support\OpenStoreFake;
use Sandadmin\Tests\Support\TestKeyProvider;

final class ApiKeyServiceTest extends TestCase
{
    private OpenStoreFake $store;
    private TestKeyProvider $keys;
    private ApiKeyService $service;
    private \DateTimeImmutable $now;
    private int $nextId = 100;

    protected function setUp(): void
    {
        $this->store = new OpenStoreFake();
        $this->keys = new TestKeyProvider();
        $this->service = new ApiKeyService($this->store, $this->keys, function (): string {
            return (string) $this->nextId++;
        });
        $this->now = new \DateTimeImmutable('@1800000000');
    }

    public function testIssueStoresNoPlainSecret(): void
    {
        $issued = $this->service->issue('org-a', ['open:read']);
        $stored = $this->store->findKey($issued->key->id);
        self::assertNotNull($stored);
        self::assertSame(hash('sha256', $issued->secret), $stored->secretHash);
        self::assertSame('sak_' . substr(hash('sha256', $issued->secret), 0, 8), $stored->prefix);
        self::assertNotSame($issued->secret, $stored->secretBox);
        self::assertStringNotContainsString($issued->secret, $stored->secretBox);
        self::assertSame($issued->secret, $this->keys->unwrapKey($stored->secretBox, 'org-a'));
    }

    public function testVerifierAcceptsValidSignature(): void
    {
        [$issued, $verifier] = $this->verifierFixture();
        $request = $this->signedRequest($issued->key->id, $issued->secret, 'nonce-123456789012', (string) $this->now->getTimestamp());
        $identity = $verifier->verify($request, 'open:read');
        self::assertSame('org-a', $identity->orgKey);
        self::assertTrue($identity->can('open:read'));
    }

    public function testVerifierRejectsReplay(): void
    {
        [$issued, $verifier] = $this->verifierFixture();
        $time = (string) $this->now->getTimestamp();
        $nonce = 'nonce-123456789013';
        $verifier->verify($this->signedRequest($issued->key->id, $issued->secret, $nonce, $time), 'open:read');
        $this->expectException(ApiAuthException::class);
        $this->expectExceptionMessage('重复请求已被拒绝');
        $verifier->verify($this->signedRequest($issued->key->id, $issued->secret, $nonce, $time), 'open:read');
    }


    public function testSameNonceIsRejectedAcrossDifferentTimestamps(): void
    {
        [$issued, $verifier] = $this->verifierFixture();
        $nonce = 'nonce-123456789098';
        $firstTime = (string) $this->now->getTimestamp();
        $secondTime = (string) ($this->now->getTimestamp() + 1);
        $verifier->verify($this->signedRequest($issued->key->id, $issued->secret, $nonce, $firstTime), 'open:read');

        try {
            $verifier->verify($this->signedRequest($issued->key->id, $issued->secret, $nonce, $secondTime), 'open:read');
            self::fail('同一 nonce 换时间戳后仍必须按重放拒绝');
        } catch (ApiAuthException $error) {
            self::assertSame('replay_rejected', $error->reason);
        }
    }

    public function testReplayCacheCoversInclusiveFutureWindowEdge(): void
    {
        [$issued, $verifier] = $this->verifierFixture();
        $time = (string) ($this->now->getTimestamp() + 300);
        $nonce = 'nonce-123456789099';
        $request = $this->signedRequest($issued->key->id, $issued->secret, $nonce, $time);
        $verifier->verify($request, 'open:read');
        $this->now = $this->now->modify('+600 seconds');
        $this->expectException(ApiAuthException::class);
        $this->expectExceptionMessage('重复请求已被拒绝');
        $verifier->verify($request, 'open:read');
    }

    public function testVerifierRejectsExpiredTimestamp(): void
    {
        [$issued, $verifier] = $this->verifierFixture();
        $time = (string) ($this->now->getTimestamp() - 301);
        $this->expectException(ApiAuthException::class);
        $this->expectExceptionMessage('请求时间戳已过期');
        $verifier->verify($this->signedRequest($issued->key->id, $issued->secret, 'nonce-123456789014', $time), 'open:read');
    }

    public function testVerifierRejectsForgedSignature(): void
    {
        [$issued, $verifier] = $this->verifierFixture();
        $request = $this->signedRequest($issued->key->id, 'wrong-secret', 'nonce-123456789015', (string) $this->now->getTimestamp());
        $this->expectException(ApiAuthException::class);
        $this->expectExceptionMessage('请求签名不正确');
        $verifier->verify($request, 'open:read');
    }

    public function testRotationRetireAndRevokeTakeEffect(): void
    {
        [$issued, $verifier] = $this->verifierFixture();
        $rotated = $this->service->rotate($issued->key);
        $time = (string) $this->now->getTimestamp();
        $old = $this->signedRequest($issued->key->id, $issued->secret, 'nonce-123456789016', $time);
        $rotatedRequest = $this->signedRequest($issued->key->id, $rotated->secret, 'nonce-123456789017', $time);
        $verifier->verify($old, 'open:read');
        $verifier->verify($rotatedRequest, 'open:read');

        $retired = $this->service->retirePrevious($rotated->key);
        try {
            $verifier->verify($this->signedRequest($retired->id, $issued->secret, 'nonce-123456789018', $time), 'open:read');
            self::fail('旧密钥收口后不应继续可用');
        } catch (ApiAuthException $error) {
            self::assertSame('signature_invalid', $error->reason);
        }
        $verifier->verify($this->signedRequest($retired->id, $rotated->secret, 'nonce-123456789019', $time), 'open:read');

        $revoked = $this->service->revoke($retired, $this->now);
        try {
            $verifier->verify($this->signedRequest($revoked->id, $rotated->secret, 'nonce-123456789020', $time), 'open:read');
            self::fail('吊销后不应可用');
        } catch (ApiAuthException $error) {
            self::assertSame('key_revoked', $error->reason);
        }
    }


    public function testSecondRotationRequiresRetireFirst(): void
    {
        $issued = $this->service->issue('org-a', ['open:read']);
        $rotated = $this->service->rotate($issued->key);
        $this->expectException(\InvalidArgumentException::class);
        $this->service->rotate($rotated->key);
    }

    public function testScopeAndOrganizationAreEnforced(): void
    {
        [$issued, $verifier] = $this->verifierFixture();
        $time = (string) $this->now->getTimestamp();
        try {
            $verifier->verify($this->signedRequest($issued->key->id, $issued->secret, 'nonce-123456789021', $time), 'open:write');
            self::fail('无 scope 不应放行');
        } catch (ApiAuthException $error) {
            self::assertSame('scope_denied', $error->reason);
            self::assertSame(403, $error->status);
        }
        $box = $this->store->findKey($issued->key->id)?->secretBox;
        self::assertIsString($box);
        $this->expectException(\RuntimeException::class);
        $this->keys->unwrapKey($box, 'org-b');
    }

    /** @return array{0: \Sandadmin\Module\OpenPlatform\IssuedApiKey, 1: ApiSignatureVerifier} */
    private function verifierFixture(): array
    {
        $issued = $this->service->issue('org-a', ['open:read']);
        $verifier = new ApiSignatureVerifier(
            $this->store,
            $this->keys,
            new MemoryReplayCache(),
            300,
            fn (): \DateTimeImmutable => $this->now,
        );
        return [$issued, $verifier];
    }

    private function signedRequest(string $keyId, string $secret, string $nonce, string $time): SignedApiRequest
    {
        $body = '{"ok":true}';
        return new SignedApiRequest(
            $keyId,
            'POST',
            '/api/open/v1/orders',
            $body,
            $time,
            $nonce,
            ApiSignatureVerifier::sign($secret, 'POST', '/api/open/v1/orders', $body, $time, $nonce),
        );
    }
}
