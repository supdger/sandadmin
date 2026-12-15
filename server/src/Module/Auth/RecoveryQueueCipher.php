<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

use Sandadmin\Application\Error\ErrorText;

/** 找回队列信封加密：本机队列里不出现联系方式、验证码或重置票据明文。 */
final readonly class RecoveryQueueCipher
{
    private const VERSION = 'v1';

    public function __construct(private readonly string $key)
    {
        if (!self::supportsSodium() || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \InvalidArgumentException(ErrorText::detail('recovery_queue_key_invalid'));
        }
    }

    public static function fromEnvironment(): ?self
    {
        if (!self::supportsSodium()) {
            return null;
        }
        $encoded = function_exists('env') ? env('SAND_RECOVERY_QUEUE_KEY', '') : getenv('SAND_RECOVERY_QUEUE_KEY');
        if (!is_string($encoded) || trim($encoded) === '') {
            return null;
        }
        $key = base64_decode(trim($encoded), true);
        if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            return null;
        }

        return new self($key);
    }

    private static function supportsSodium(): bool
    {
        return extension_loaded('sodium') && defined('SODIUM_CRYPTO_SECRETBOX_KEYBYTES');
    }

    public function seal(string $channel, string $target, string $proof): string
    {
        $payload = json_encode([
            'channel' => $channel,
            'target' => $target,
            'proof' => $proof,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = sodium_crypto_secretbox($payload, $nonce, $this->key);

        return self::VERSION . ':' . base64_encode($nonce) . ':' . base64_encode($ciphertext);
    }

    /** @return array{channel: string, target: string, proof: string}|null */
    public function open(string $envelope): ?array
    {
        $parts = explode(':', $envelope);
        if (count($parts) !== 3 || $parts[0] !== self::VERSION) {
            return null;
        }
        $nonce = base64_decode($parts[1], true);
        $ciphertext = base64_decode($parts[2], true);
        if (!is_string($nonce) || !is_string($ciphertext) || strlen($nonce) !== SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $payload = sodium_crypto_secretbox_open($ciphertext, $nonce, $this->key);
        if (!is_string($payload)) {
            return null;
        }
        $data = json_decode($payload, true);
        if (!is_array($data)) {
            return null;
        }
        $channel = $data['channel'] ?? null;
        $target = $data['target'] ?? null;
        $proof = $data['proof'] ?? null;
        if (!is_string($channel) || !is_string($target) || !is_string($proof) || $target === '') {
            return null;
        }

        return ['channel' => $channel, 'target' => $target, 'proof' => $proof];
    }
}
