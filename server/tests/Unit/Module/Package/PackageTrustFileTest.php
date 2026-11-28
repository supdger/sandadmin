<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Package\PackageTrustFile;
use Sandadmin\Module\Package\PackageTrustKey;

/** 信任根 schema 校验：坏输入必须产生 problem，由调用方 fail-closed。 */
final class PackageTrustFileTest extends TestCase
{
    public function testOfficialEmptyRootIsValid(): void
    {
        $parsed = PackageTrustFile::parse('{"version":1,"keys":[],"revoked_kids":[]}', PackageTrustKey::SOURCE_OFFICIAL);

        self::assertSame([], $parsed['problems']);
        self::assertSame([], $parsed['keys']);
    }

    public function testFingerprintMismatchIsRejected(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $doc = $this->document([$this->entry('official-main', sodium_crypto_sign_publickey($pair), str_repeat('0', 64))]);

        $parsed = PackageTrustFile::parse($doc, PackageTrustKey::SOURCE_OFFICIAL);

        self::assertContains('fingerprint_mismatch:official-main', $parsed['problems']);
    }

    public function testDuplicateKidAndDuplicateKeyAreRejected(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $publicKey = sodium_crypto_sign_publickey($pair);
        $first = $this->entry('official-main', $publicKey);
        $second = $this->entry('official-main', $publicKey);
        $parsed = PackageTrustFile::parse($this->document([$first, $second]), PackageTrustKey::SOURCE_OFFICIAL);
        self::assertContains('duplicate_kid:official-main', $parsed['problems']);

        $third = $this->entry('official-other', $publicKey);
        $again = PackageTrustFile::parse($this->document([$first, $third]), PackageTrustKey::SOURCE_OFFICIAL);
        self::assertContains('duplicate_key:official-other', $again['problems']);
    }

    public function testBadBase64AndWrongLengthAreRejected(): void
    {
        $bad = [
            'kid' => 'official-main',
            'alg' => 'Ed25519',
            'public_key' => '!!bad-key!!',
            'fingerprint' => str_repeat('0', 64),
        ];
        $parsed = PackageTrustFile::parse($this->document([$bad]), PackageTrustKey::SOURCE_OFFICIAL);
        self::assertContains('invalid_public_key:official-main', $parsed['problems']);

        $short = $bad;
        $short['public_key'] = base64_encode(str_repeat('k', 16));
        $again = PackageTrustFile::parse($this->document([$short]), PackageTrustKey::SOURCE_OFFICIAL);
        self::assertContains('invalid_public_key:official-main', $again['problems']);
    }

    public function testKidScopesAreEnforced(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $testEntry = $this->entry('official-test-main', sodium_crypto_sign_publickey($pair));
        $official = PackageTrustFile::parse($this->document([$testEntry]), PackageTrustKey::SOURCE_OFFICIAL);
        self::assertContains('invalid_kid_scope:official-test-main', $official['problems']);

        $development = PackageTrustFile::parse($this->document([$testEntry]), PackageTrustKey::SOURCE_TEST);
        self::assertSame([], $development['problems']);

        $deployment = PackageTrustFile::parse($this->document([$testEntry]), PackageTrustKey::SOURCE_WHITELIST);
        self::assertContains('invalid_kid_scope:official-test-main', $deployment['problems']);
    }

    public function testUnknownFieldsAndBadRevokedKidsAreRejected(): void
    {
        $withExtra = '{"version":1,"keys":[],"revoked_kids":[],"secret_seed":"x"}';
        $parsed = PackageTrustFile::parse($withExtra, PackageTrustKey::SOURCE_OFFICIAL);
        self::assertContains('invalid_schema', $parsed['problems']);

        $badRevoked = '{"version":1,"keys":[],"revoked_kids":["BAD KID"]}';
        $again = PackageTrustFile::parse($badRevoked, PackageTrustKey::SOURCE_OFFICIAL);
        self::assertContains('invalid_revoked_kid', $again['problems']);
    }

    public function testWhitelistCannotCarryRevocations(): void
    {
        $doc = '{"version":1,"keys":[],"revoked_kids":["official-main"]}';

        $parsed = PackageTrustFile::parse($doc, PackageTrustKey::SOURCE_WHITELIST);

        self::assertContains('whitelist_revoked_kids_not_allowed', $parsed['problems']);
    }

    /** @param list<array<string, string>> $entries */
    private function document(array $entries): string
    {
        $encoded = json_encode(['version' => 1, 'keys' => $entries, 'revoked_kids' => []], JSON_UNESCAPED_SLASHES);
        self::assertIsString($encoded);

        return $encoded;
    }

    /** @return array<string, string> */
    private function entry(string $kid, string $publicKey, ?string $fingerprint = null): array
    {
        return [
            'kid' => $kid,
            'alg' => 'Ed25519',
            'public_key' => base64_encode($publicKey),
            'fingerprint' => $fingerprint ?? PackageTrustKey::fingerprintFor($publicKey),
        ];
    }
}
