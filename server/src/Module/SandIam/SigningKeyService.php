<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\SandIam;

use Sandadmin\Domain\Crypto\KeyProviderInterface;

/**
 * SandIAM RS256 签名密钥。数据库只存主密钥包裹后的私钥密文；
 * JWKS 输出只含公开参数，pem 扩展字段不出现在公开端点。
 */
final class SigningKeyService
{
    public function __construct(
        private readonly SandIamStore $store,
        private readonly KeyProviderInterface $keys,
    ) {
    }

    /** @return array{kid:string,private_pem:string,public_pem:string,public_jwk:array<string,mixed>} */
    public function activeMaterial(): array
    {
        $row = $this->store->activeSigningKey();
        if ($row === null) {
            $row = $this->generate();
        }
        return $this->material($row);
    }

    /** @return array{kid:string,private_pem:string,public_pem:string,public_jwk:array<string,mixed>}|null */
    public function materialForKid(string $kid): ?array
    {
        $row = $this->store->signingKeyByKid($kid);

        return $row === null ? null : $this->material($row);
    }

    /**
     * @param array<string,mixed> $row
     * @return array{kid:string,private_pem:string,public_pem:string,public_jwk:array<string,mixed>}
     */
    private function material(array $row): array
    {
        $publicJwk = $this->publicJwk(IamSql::str($row['public_jwk'] ?? null));
        $publicPem = IamSql::str($publicJwk['pem'] ?? null);

        return [
            'kid' => IamSql::str($row['kid'] ?? null),
            'private_pem' => $this->keys->unwrapKey(IamSql::str($row['private_key_encrypted'] ?? null), 'sandiam-signing'),
            'public_pem' => $publicPem,
            'public_jwk' => $publicJwk,
        ];
    }

    /**
     * 生成新 active 密钥并把旧 active 转为 retired；旧密钥仍在 JWKS 与验签清单内，
     * 调用方因此可以先发布新 JWKS，再让旧令牌自然过期，完成平滑轮换。
     *
     * @return array{kid:string,private_pem:string,public_pem:string,public_jwk:array<string,mixed>}
     */
    public function rotate(): array
    {
        return $this->store->connection()->transactional(function (): array {
            $current = $this->store->activeSigningKey();
            $created = $this->generate();
            if ($current !== null && IamSql::str($current['kid']) !== IamSql::str($created['kid'])) {
                $this->store->retireSigningKey(IamSql::int($current['id']));
            }

            return $this->material($created);
        });
    }

    /** @return array{keys:list<array<string,mixed>>} */
    public function jwks(): array
    {
        $rows = $this->store->publicSigningKeys();
        if ($rows === []) {
            $this->generate();
            $rows = $this->store->publicSigningKeys();
        }
        $keys = [];
        foreach ($rows as $row) {
            $jwk = $this->publicJwk(IamSql::str($row['public_jwk'] ?? null));
            unset($jwk['pem']);
            $keys[] = $jwk;
        }

        return ['keys' => $keys];
    }

    /** @return array<string, mixed> */
    private function generate(): array
    {
        $resource = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        $privatePem = '';
        if ($resource === false || !openssl_pkey_export($resource, $privatePem) || !is_string($privatePem) || $privatePem === '') {
            throw new \RuntimeException('SandIAM signing key generation failed');
        }
        $details = openssl_pkey_get_details($resource);
        if (!is_array($details) || !isset($details['rsa'], $details['key']) || !is_array($details['rsa'])) {
            throw new \RuntimeException('SandIAM signing key read failed');
        }
        $kid = 'siam_key_' . bin2hex(random_bytes(8));
        $publicJwk = [
            'kty' => 'RSA',
            'use' => 'sig',
            'alg' => 'RS256',
            'kid' => $kid,
            'n' => Rs256Jwt::b64(IamSql::str($details['rsa']['n'] ?? null)),
            'e' => Rs256Jwt::b64(IamSql::str($details['rsa']['e'] ?? null)),
            'pem' => IamSql::str($details['key']),
        ];
        $json = json_encode($publicJwk, JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('SandIAM public key encoding failed');
        }

        return $this->store->createSigningKey(
            $kid,
            $json,
            $this->keys->wrapKey($privatePem, 'sandiam-signing'),
        );
    }

    /** @return array<string, mixed> */
    private function publicJwk(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded) || ($decoded['kty'] ?? null) !== 'RSA') {
            throw new \RuntimeException('SandIAM public key material is corrupt');
        }
        $jwk = [];
        foreach ($decoded as $key => $value) {
            if (!is_string($key)) {
                throw new \RuntimeException('SandIAM public key material is corrupt');
            }
            $jwk[$key] = $value;
        }

        return $jwk;
    }
}
