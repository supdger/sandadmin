<?php

declare(strict_types=1);

namespace Sandadmin\Tests\Support;

use Sandadmin\Domain\Crypto\CryptoException;
use Sandadmin\Domain\Crypto\KeyProviderInterface;
use Sandadmin\Infra\Crypto\GcmCipher;

/** 测试主密钥口：用真实 AES-GCM 包裹格式，密钥材料固定在测试进程内。 */
final class TestKeyProvider implements KeyProviderInterface
{
    public function currentKeyVersion(): string
    {
        return 'v1';
    }

    public function masterKey(string $keyVersion): string
    {
        if ($keyVersion !== 'v1') {
            throw CryptoException::unknownKeyVersion();
        }
        return str_repeat('k', 32);
    }

    public function wrapKey(string $secret, string $orgId = self::DEFAULT_ORG): string
    {
        if ($secret === '') {
            throw CryptoException::emptySecret();
        }
        return GcmCipher::seal($this->masterKey('v1'), 'v1', $secret, $orgId);
    }

    public function unwrapKey(string $wrapped, string $orgId = self::DEFAULT_ORG): string
    {
        [$version, $nonce, $cipher, $tag] = GcmCipher::parse($wrapped);
        return GcmCipher::open($this->masterKey($version), $nonce, $cipher, $tag, $orgId);
    }
}
