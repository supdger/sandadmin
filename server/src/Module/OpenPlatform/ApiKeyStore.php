<?php

declare(strict_types=1);

namespace Sandadmin\Module\OpenPlatform;

interface ApiKeyStore
{
    public function saveKey(ApiKey $key): void;

    /** 只在快照仍处活动且密钥摘要未变时原子替换；并发吊销或轮换返回 false。 */
    public function saveActiveKeyChange(ApiKey $expected, ApiKey $next): bool;

    public function findKey(string $id): ?ApiKey;
}
