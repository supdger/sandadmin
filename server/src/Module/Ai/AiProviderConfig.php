<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

/** 供应商配置的安全视图；绝不携带明文密钥。 */
final readonly class AiProviderConfig
{
    public function __construct(
        public int $id,
        public int $orgId,
        public string $name,
        public string $driver,
        public string $endpoint,
        public string $model,
        public string $keyCiphertext,
        public string $keyLast4,
        public int $status,
        public int $version,
    ) {
    }

    /** @return array<string, string|int|bool> */
    public function publicArray(): array
    {
        return [
            'id' => (string) $this->id,
            'org_id' => (string) $this->orgId,
            'name' => $this->name,
            'driver' => $this->driver,
            'endpoint' => $this->endpoint,
            'model' => $this->model,
            'has_key' => $this->keyCiphertext !== '',
            'key_last4' => $this->keyLast4,
            'status' => $this->status,
            'version' => $this->version,
        ];
    }
}
