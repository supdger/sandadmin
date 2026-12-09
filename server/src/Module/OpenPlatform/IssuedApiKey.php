<?php

declare(strict_types=1);

namespace Sandadmin\Module\OpenPlatform;

/** 签发/轮换当次返回值；secret 只在这一份内存对象中出现，不落库、不进日志。 */
final readonly class IssuedApiKey
{
    public function __construct(
        public ApiKey $key,
        public string $secret,
    ) {
    }
}
