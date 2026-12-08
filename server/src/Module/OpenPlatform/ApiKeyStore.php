<?php

declare(strict_types=1);

namespace Sandadmin\Module\OpenPlatform;

interface ApiKeyStore
{
    public function saveKey(ApiKey $key): void;

    public function findKey(string $id): ?ApiKey;
}
