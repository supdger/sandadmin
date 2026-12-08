<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

use Sandadmin\Domain\Crypto\FieldCipher;

/**
 * 只保存密文的敏感字符串。明文不作为对象属性存在，var_export 与 serialize
 * 最多暴露密文；还原明文必须显式传入字段级加密器。
 */
final readonly class SensitiveString implements \Stringable, \JsonSerializable
{
    public const MASK = Redactor::MASK;

    private function __construct(private string $ciphertext)
    {
    }

    public static function protect(string $plaintext, FieldCipher $cipher): self
    {
        return new self($cipher->encrypt($plaintext));
    }

    /** @throws \InvalidArgumentException 密文为空 */
    public static function fromCiphertext(string $ciphertext): self
    {
        if ($ciphertext === '') {
            throw new \InvalidArgumentException('SENSITIVE_STRING_INVALID');
        }

        return new self($ciphertext);
    }

    public function reveal(FieldCipher $cipher): string
    {
        return $cipher->decrypt($this->ciphertext);
    }

    /** 密文可持久化；它不是明文，但只有持对应主密钥的加密器能还原。 */
    public function getCiphertext(): string
    {
        return $this->ciphertext;
    }

    public function __toString(): string
    {
        return self::MASK;
    }

    public function jsonSerialize(): string
    {
        return self::MASK;
    }

    /** @param array{ciphertext?: mixed} $state */
    public static function __set_state(array $state): self
    {
        $ciphertext = $state['ciphertext'] ?? null;
        if (!is_string($ciphertext)) {
            throw new \InvalidArgumentException('SENSITIVE_STRING_INVALID');
        }

        return self::fromCiphertext($ciphertext);
    }
}
