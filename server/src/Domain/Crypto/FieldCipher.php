<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Crypto;

/** 字段级加密端口：实现方负责密钥版本与轮换。 */
interface FieldCipher
{
    public function encrypt(string $plaintext): string;

    /** @throws CryptoException 密文格式错、密钥版本未知或校验失败 */
    public function decrypt(string $ciphertext): string;
}
