<?php

declare(strict_types=1);

namespace Sandadmin\Module\OpenPlatform;

use Sandadmin\Application\Error\ErrorText;

/** 开放平台密钥快照。secret_box 是主密钥包裹后的 HMAC 密钥密文，绝不是明文。 */
final readonly class ApiKey
{
    /** @param list<string> $scopes */
    public function __construct(
        public string $id,
        public string $orgKey,
        public string $prefix,
        public string $secretHash,
        public string $secretBox,
        public ?string $previousSecretHash,
        public ?string $previousSecretBox,
        public array $scopes,
        public int $status,
        public ?\DateTimeImmutable $expireTime,
        public ?\DateTimeImmutable $revokeTime,
    ) {
        if ($id === '' || $orgKey === '' || $prefix === '' || $secretHash === '' || $secretBox === '') {
            throw new \InvalidArgumentException(ErrorText::detail('api_key_snapshot_field_missing'));
        }
        if (preg_match('/^[a-z0-9][a-z0-9_.-]{0,63}$/', $orgKey) !== 1) {
            throw new \InvalidArgumentException(ErrorText::detail('org_key_format_invalid'));
        }
    }

    public function usable(\DateTimeImmutable $now): bool
    {
        return $this->status === 1 && $this->revokeTime === null
            && ($this->expireTime === null || $this->expireTime > $now);
    }

    /** @return list<string> 双活窗口内的 HMAC 密钥密文，当前在前。 */
    public function secretBoxes(): array
    {
        return array_values(array_filter([$this->secretBox, $this->previousSecretBox], static fn (?string $box): bool => is_string($box) && $box !== ''));
    }

    public function allowsScope(string $scope): bool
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
