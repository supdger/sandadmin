<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Config;

use Sandadmin\Infra\Crypto\Crypto;
use Sandadmin\Module\Config\ConfigCipher;

final class CryptoConfigCipher implements ConfigCipher
{
    public function __construct(private readonly Crypto $crypto)
    {
    }

    public function encrypt(string $plaintext): string
    {
        return $this->crypto->encrypt($plaintext);
    }

    public function decrypt(string $ciphertext): string
    {
        return $this->crypto->decrypt($ciphertext);
    }
}
