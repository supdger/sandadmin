<?php

declare(strict_types=1);

namespace Sandadmin\Module\OpenPlatform;

/** 已验签的 API 调用方身份；不含密钥材料。 */
final readonly class ApiIdentity
{
    /** @param list<string> $scopes */
    public function __construct(
        public string $keyId,
        public string $orgKey,
        public array $scopes,
    ) {
    }

    public function can(string $scope): bool
    {
        foreach ($this->scopes as $owned) {
            if ($owned === '*' || $owned === $scope) {
                return true;
            }
            if (str_ends_with($owned, ':*') && str_starts_with($scope, substr($owned, 0, -1))) {
                return true;
            }
        }
        return false;
    }
}
